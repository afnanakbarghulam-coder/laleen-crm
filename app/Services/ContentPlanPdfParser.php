<?php

namespace App\Services;

use App\Support\ContentCalendarBrand;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use Smalot\PdfParser\Parser as SmalotPdfParser;
use Throwable;

class ContentPlanPdfParser
{
    private const MONTH_MAP = [
        'jan' => 1, 'january' => 1,
        'feb' => 2, 'february' => 2,
        'mar' => 3, 'march' => 3,
        'apr' => 4, 'april' => 4,
        'may' => 5,
        'jun' => 6, 'june' => 6,
        'jul' => 7, 'july' => 7,
        'aug' => 8, 'august' => 8,
        'sep' => 9, 'sept' => 9, 'september' => 9,
        'oct' => 10, 'october' => 10,
        'nov' => 11, 'november' => 11,
        'dec' => 12, 'december' => 12,
    ];

    /**
     * Standalone uppercase words that must NOT be glued onto a preceding uppercase word
     * when rejoining wrapped uppercase CTA tokens like "GIVEAW\nAY" -> "GIVEAWAY".
     */
    private const STANDALONE_UPPER_WORDS = [
        'DM', 'TO', 'FOR', 'OR', 'AND', 'THE', 'OFF', 'QAR', 'PKT', 'PKR', 'VIP',
        'NEW', 'NOW', 'IG', 'FB', 'TT', 'CTA', 'WIN', 'ALL', 'GET', 'OUR', 'YOU',
        'IN', 'ON', 'AT', 'BY', 'IS', 'IT', 'BE', 'AS', 'OF', 'NO', 'YES', 'FREE',
        'BOOK', 'LINK', 'BIO', 'DAY', 'MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT', 'SUN',
        'JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC',
        'AM', 'PM', 'AST', 'QAT', 'PART', 'ONLY', 'WITH', 'YOUR', 'THIS', 'THAT',
    ];

    private ContentPlanBlueprintExtractor $blueprintExtractor;

    protected ?string $fallbackMonthKey = null;

    public function __construct(?ContentPlanBlueprintExtractor $blueprintExtractor = null)
    {
        $this->blueprintExtractor = $blueprintExtractor ?? new ContentPlanBlueprintExtractor();
    }

    /**
     * Extract text + X/Y coordinates from an uploaded PDF (using smalot/pdfparser getDataTm()
     * with pdftotext -layout fallback) and parse it into structured Stories or Reels records.
     *
     * @param  array{brand?: ?string, plan_type?: ?string, start_year?: ?int}  $options
     * @return array<string, mixed>
     */
    public function parseFile(UploadedFile|string $pdfSource, array $options = []): array
    {
        $filePath = $pdfSource instanceof UploadedFile ? $pdfSource->getRealPath() : $pdfSource;
        if (! is_string($filePath) || $filePath === '' || ! is_file($filePath)) {
            throw new RuntimeException('Invalid PDF file provided.');
        }

        [$rawText, $pagesTokens, $method, $streamText] = $this->extractDocumentFromPdf($filePath);
        if (trim($rawText) === '' && trim($streamText) === '' && empty($pagesTokens)) {
            throw new RuntimeException('Could not extract readable text from this PDF. Please make sure the PDF contains selectable text (not a flat scanned image).');
        }

        return $this->parseDocument($rawText, $pagesTokens, $options, $method, $streamText);
    }

    /**
     * Parse raw extracted text into structured Stories or Reels data for either brand.
     *
     * @param  array{brand?: ?string, plan_type?: ?string, start_year?: ?int}  $options
     * @return array<string, mixed>
     */
    public function parseText(string $rawText, array $options = []): array
    {
        return $this->parseDocument($rawText, [], $options, 'raw_text', '');
    }

    /**
     * Parse pre-extracted positioned page tokens `[['x' => float, 'y' => float, 'text' => string], ...]`
     * into structured Stories or Reels data.
     *
     * @param  list<list<array{x: float, y: float, text: string}>>  $pagesTokens
     * @param  array{brand?: ?string, plan_type?: ?string, start_year?: ?int}  $options
     * @return array<string, mixed>
     */
    public function parsePositionedPages(array $pagesTokens, array $options = []): array
    {
        $visualText = $this->buildVisualTextFromPages($pagesTokens);

        return $this->parseDocument($visualText, $pagesTokens, $options, 'coordinates', '');
    }

    /**
     * Core orchestration pipeline with smart auto-detection and automatic opposite-type recovery.
     *
     * @param  list<list<array{x: float, y: float, text: string}>>  $pagesTokens
     * @param  array{brand?: ?string, plan_type?: ?string, start_year?: ?int}  $options
     * @return array<string, mixed>
     */
    protected function parseDocument(
        string $rawText,
        array $pagesTokens,
        array $options,
        string $method,
        string $streamText = ''
    ): array {
        $text = $this->normalizeText($rawText);
        $normalizedStream = $streamText !== '' ? $this->normalizeText($streamText) : '';
        if ($text === '' && $normalizedStream !== '') {
            $text = $normalizedStream;
        }
        if ($text === '' && ! empty($pagesTokens)) {
            $text = $this->normalizeText($this->buildVisualTextFromPages($pagesTokens));
        }

        if ($text === '') {
            throw new RuntimeException('Uploaded PDF contains no parseable text.');
        }

        $detectionText = trim($text . "\n" . $normalizedStream);
        $detectedBrand = $this->detectBrand($detectionText);
        $detectedPlanType = $this->detectPlanType($detectionText);

        $rawBrandOpt = isset($options['brand']) ? strtolower(trim((string) $options['brand'])) : '';
        $requestedBrand = in_array($rawBrandOpt, ContentCalendarBrand::keys(), true) ? $rawBrandOpt : null;

        $rawPlanOpt = isset($options['plan_type']) ? strtolower(trim((string) $options['plan_type'])) : '';
        $requestedPlanType = in_array($rawPlanOpt, [ContentCalendarBrand::PLAN_STORIES, ContentCalendarBrand::PLAN_REELS], true)
            ? $rawPlanOpt
            : null;

        $brand = $requestedBrand ?? $detectedBrand;
        $planType = $requestedPlanType ?? $detectedPlanType;

        $rawTargetMonth = isset($options['target_month']) ? trim((string) $options['target_month']) : '';
        $this->fallbackMonthKey = preg_match('/^\d{4}-\d{2}$/', $rawTargetMonth) ? $rawTargetMonth : null;

        $inferredYear = $this->inferStartYear($detectionText, $this->fallbackMonthKey);
        $startYear = ! empty($options['start_year']) && is_numeric($options['start_year'])
            ? max(2020, min(2040, (int) $options['start_year']))
            : $inferredYear;

        try {
            $result = $this->runParserFor($brand, $planType, $text, $pagesTokens, $startYear, $normalizedStream);
            $autoRecoveredPlanType = false;

            // Smart recovery: if selected Plan Type yields 0 days/items while the opposite Plan Type succeeds cleanly,
            // automatically recover to the valid Plan Type and inform the user clearly.
            if ((int) ($result['days_count'] ?? 0) === 0 || (int) ($result['items_count'] ?? 0) === 0) {
                $oppositePlanType = $planType === ContentCalendarBrand::PLAN_REELS
                    ? ContentCalendarBrand::PLAN_STORIES
                    : ContentCalendarBrand::PLAN_REELS;

                $altResult = $this->runParserFor($brand, $oppositePlanType, $text, $pagesTokens, $startYear, $normalizedStream);
                if ((int) ($altResult['days_count'] ?? 0) > 0 && (int) ($altResult['items_count'] ?? 0) > 0) {
                    $recoveryNote = $oppositePlanType === ContentCalendarBrand::PLAN_REELS
                        ? 'Detected Reels Plan instead of Stories Plan'
                        : 'Detected Stories Plan instead of Reels Plan';

                    $altNotes = is_array($altResult['notes'] ?? null) ? $altResult['notes'] : [];
                    array_unshift($altNotes, $recoveryNote);
                    $altResult['notes'] = array_values(array_unique($altNotes));

                    $result = $altResult;
                    $planType = $oppositePlanType;
                    $autoRecoveredPlanType = true;
                }
            }
        } finally {
            $this->fallbackMonthKey = null;
        }

        $brandMeta = ContentCalendarBrand::meta($brand);
        $dateRangeLabel = $this->formatDateRangeLabel(
            $result['date_range_start'] ?? null,
            $result['date_range_end'] ?? null
        );

        $blueprint = $planType === ContentCalendarBrand::PLAN_REELS
            ? $this->blueprintExtractor->extractReelsBlueprint($text, $normalizedStream, $pagesTokens)
            : $this->blueprintExtractor->extractStoriesBlueprint($text, $normalizedStream, $pagesTokens);

        $blueprintBadges = $this->blueprintExtractor->buildPreviewBadges($planType, $result, $blueprint);

        return array_merge($result, [
            'brand' => $brand,
            'brand_label' => $brandMeta['label'],
            'detected_brand' => $detectedBrand,
            'plan_type' => $planType,
            'detected_plan_type' => $detectedPlanType,
            'auto_recovered_plan_type' => $autoRecoveredPlanType,
            'date_range_label' => $dateRangeLabel,
            'blueprint' => $blueprint,
            'blueprint_badges' => $blueprintBadges,
            'start_year' => $startYear,
            'inferred_year' => $inferredYear,
            'extraction_method' => $method,
        ]);
    }

    /**
     * Detect whether a Stories PDF uses the legacy Laleen Rituals 4-Story 6-column format
     * rather than the Unified 30-Day 5-Story Daily Content Plan standard.
     *
     * @param  list<list<array{x: float, y: float, text: string}>>  $pagesTokens
     */
    protected function isLegacyFourStoryFormat(string $brand, string $text, array $pagesTokens): bool
    {
        if ($brand !== ContentCalendarBrand::RITUALS) {
            return false;
        }

        $lower = mb_strtolower($text);

        // Explicit Unified 5-Story markers always take precedence over legacy 4-Story format
        if (str_contains($lower, '5-story')
            || str_contains($lower, 'weekly master rotation')
            || str_contains($lower, 'template reference')
            || preg_match('/(?:^|\n)\s*S5\s*(?:\d{1,2}\s*:\s*\d{2}|[·•\-:|]?\s*10:30|5[A-D]\b)/im', $text) === 1
            || preg_match('/\bStack\s*:\s*1[A-D]\s+2[A-D]\s+3[A-D]\s+4[A-D]\s+5[A-D]\b/i', $text) === 1) {
            return false;
        }

        if (str_contains($lower, '4-story')) {
            return true;
        }

        if (str_contains($lower, 'story 1') && str_contains($lower, 'story 2') && str_contains($lower, 'story 3') && str_contains($lower, 'story 4')) {
            return true;
        }

        foreach ($pagesTokens as $pageTokens) {
            foreach ($this->groupTokensIntoLines($pageTokens, 4.0) as $line) {
                if ($this->detectRitualsHeaderColumns($line['tokens']) !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<list<array{x: float, y: float, text: string}>>  $pagesTokens
     * @return array<string, mixed>
     */
    protected function runParserFor(
        string $brand,
        string $planType,
        string $text,
        array $pagesTokens,
        int $startYear,
        string $streamText = ''
    ): array {
        if ($planType === ContentCalendarBrand::PLAN_REELS) {
            if (! empty($pagesTokens)) {
                $coordResult = $this->parseReelsFromCoordinates($pagesTokens, $brand, $startYear, $streamText);
                if ($coordResult !== null && $coordResult['items_count'] > 0) {
                    return $coordResult;
                }
            }

            $textResult = $this->parseReelsPlan($text, $brand, $startYear);
            if ($textResult['items_count'] > 0) {
                return $textResult;
            }

            if ($streamText !== '' && $streamText !== $text) {
                $streamResult = $this->parseReelsPlan($streamText, $brand, $startYear);
                if ($streamResult['items_count'] > 0) {
                    return $streamResult;
                }
            }

            return $textResult;
        }

        // Preserve full backward compatibility for legacy 4-Story Laleen Rituals 6-column PDFs
        if ($this->isLegacyFourStoryFormat($brand, $text, $pagesTokens)) {
            if (! empty($pagesTokens)) {
                $coordResult = $this->parseRitualsStoriesFromCoordinates($pagesTokens, $startYear);
                if ($coordResult !== null && $coordResult['days_count'] > 0 && $coordResult['items_count'] > 0) {
                    return $coordResult;
                }
            }

            return $this->parseRitualsStoriesPlan($text, $startYear);
        }

        // Unified 30-Day 5-Story Daily Content Plan (identical standard for BOTH Salon & Rituals)
        $best = null;
        if (! empty($pagesTokens)) {
            $coordResult = $this->parseSalonStoriesFromCoordinates($pagesTokens, $startYear, $brand);
            if ($coordResult !== null && $coordResult['days_count'] > 0 && $coordResult['items_count'] > 0) {
                $best = $coordResult;
            }
        }

        $textResult = $this->parseSalonStoriesPlan($text, $startYear, $brand);
        if ($best === null || $textResult['items_count'] > $best['items_count']) {
            $best = $textResult;
        }

        if ($streamText !== '' && $streamText !== $text && ($best === null || $best['items_count'] < 150)) {
            $streamResult = $this->parseSalonStoriesPlan($streamText, $startYear, $brand);
            if ($best === null || $streamResult['items_count'] > $best['items_count']) {
                $best = $streamResult;
            }
        }

        return $best ?? $textResult;
    }

    // =========================================================================
    // COORDINATE-AWARE PDF EXTRACTION ENGINE (smalot/pdfparser getDataTm + fallback)
    // =========================================================================

    /**
     * Extract both X/Y positioned tokens per page (via smalot/pdfparser getDataTm)
     * and reconstructed layout text, falling back to `pdftotext -layout` if needed.
     *
     * @return array{0: string, 1: list<list<array{x: float, y: float, text: string}>>, 2: string}
     */
    protected function extractDocumentFromPdf(string $filePath): array
    {
        $smalotError = null;
        $pagesTokens = [];
        $fallbackTextChunks = [];

        try {
            $parser = new SmalotPdfParser();
            $pdf = $parser->parseFile($filePath);
            $pages = $pdf->getPages();

            foreach ($pages as $page) {
                $rawEntries = [];
                try {
                    $dataTm = $page->getDataTm();
                    foreach ($dataTm as $entry) {
                        if (! is_array($entry) || count($entry) < 2) {
                            continue;
                        }
                        $tm = is_array($entry[0]) ? $entry[0] : [];
                        $rawStr = $this->cleanTokenString((string) $entry[1]);
                        if ($rawStr === '') {
                            continue;
                        }
                        $rawEntries[] = [
                            'x' => (float) ($tm[4] ?? 0.0),
                            'y' => (float) ($tm[5] ?? 0.0),
                            'text' => $rawStr,
                        ];
                    }
                } catch (Throwable) {
                    $rawEntries = [];
                }

                $tokens = $this->coalescePerGlyphPageTokens($rawEntries);

                if (! empty($tokens)) {
                    $tokens = $this->normalizePageCoordinateOrientation($tokens);
                    $pagesTokens[] = $tokens;
                }

                $pageText = trim((string) $page->getText());
                if ($pageText !== '') {
                    $fallbackTextChunks[] = $pageText;
                }
            }

            $streamText = trim(implode("\n\n", $fallbackTextChunks));
            if ($streamText === '') {
                $streamText = trim((string) $pdf->getText());
            }

            $visualText = ! empty($pagesTokens) ? $this->buildVisualTextFromPages($pagesTokens) : '';
            $rawText = $visualText !== '' ? $visualText : $streamText;

            if ($rawText !== '' || $streamText !== '' || ! empty($pagesTokens)) {
                $method = ! empty($pagesTokens) ? 'smalot/pdfparser:coordinates' : 'smalot/pdfparser:text';

                return [$rawText, $pagesTokens, $method, $streamText];
            }
        } catch (Throwable $e) {
            $smalotError = $e->getMessage();
        }

        $fallback = $this->tryPdftotextFallback($filePath);
        if ($fallback !== null && trim($fallback) !== '') {
            return [$fallback, [], 'pdftotext:-layout', $fallback];
        }

        if ($smalotError !== null) {
            throw new RuntimeException('Unable to read PDF file: ' . $smalotError);
        }

        return ['', [], 'smalot/pdfparser', ''];
    }

    /**
     * Coalesce per-glyph `getDataTm()` PDF streams (e.g. Chromium / Skia / Playwright / WeasyPrint exports
     * that emit 1 character per token plus explicit `" "` space tokens) into intact cell/phrase tokens,
     * splitting strictly on real table column gutters (`dx > max(14.0, medianGlyphStep * 2.55)`).
     * Non-per-glyph PDFs (Dompdf, ReportLab, Canva phrase runs) simply have blank whitespace tokens stripped.
     *
     * @param  list<array{x: float, y: float, text: string}>  $rawEntries
     * @return list<array{x: float, y: float, text: string}>
     */
    protected function coalescePerGlyphPageTokens(array $rawEntries): array
    {
        if (empty($rawEntries)) {
            return [];
        }

        $shortCount = 0;
        $nonEmptyCount = 0;
        foreach ($rawEntries as $e) {
            if ($e['text'] === '') {
                continue;
            }
            $nonEmptyCount++;
            if (mb_strlen($e['text']) <= 2) {
                $shortCount++;
            }
        }

        $isPerGlyph = $nonEmptyCount >= 25 && ($shortCount / $nonEmptyCount) >= 0.55;

        if (! $isPerGlyph) {
            $filtered = [];
            foreach ($rawEntries as $e) {
                if (trim($e['text']) === '') {
                    continue;
                }
                $filtered[] = $e;
            }

            return $filtered;
        }

        // Group raw glyph entries (including explicit space tokens) by visual baseline Y, preserving top-to-bottom stream order
        $yGroups = [];
        foreach ($rawEntries as $e) {
            $placed = false;
            $lastIdx = count($yGroups) - 1;
            if ($lastIdx >= 0 && abs($yGroups[$lastIdx]['y'] - $e['y']) <= 2.5) {
                $yGroups[$lastIdx]['items'][] = $e;
                $placed = true;
            } else {
                // Check recent nearby Y groups in case multi-column drawing jumped back to an already-seen baseline
                for ($g = $lastIdx - 1; $g >= max(0, $lastIdx - 25); $g--) {
                    if (abs($yGroups[$g]['y'] - $e['y']) <= 2.5) {
                        $yGroups[$g]['items'][] = $e;
                        $placed = true;
                        break;
                    }
                }
            }
            if (! $placed) {
                $yGroups[] = [
                    'y' => $e['y'],
                    'items' => [$e],
                ];
            }
        }

        $coalesced = [];
        foreach ($yGroups as $group) {
            $items = $group['items'];
            usort($items, static fn (array $a, array $b): int => $a['x'] <=> $b['x']);

            // Estimate typical glyph advance on this specific line so large headings (22pt) never split mid-word
            // while body/table lines (8-10pt) split cleanly across column gutters (>= 14pt).
            $steps = [];
            $itemCount = count($items);
            for ($i = 1; $i < $itemCount; $i++) {
                $dx = $items[$i]['x'] - $items[$i - 1]['x'];
                if ($dx >= 1.5 && $dx <= 26.0) {
                    $steps[] = $dx;
                }
            }

            $medianStep = 5.5;
            if (! empty($steps)) {
                sort($steps);
                $medianStep = $steps[(int) floor(count($steps) / 2)];
                $medianStep = max(3.5, min(22.0, $medianStep));
            }
            $columnSplitThreshold = max(14.0, $medianStep * 2.55);

            $segStartX = null;
            $segY = $group['y'];
            $segText = '';
            $prevX = null;

            foreach ($items as $it) {
                if ($prevX !== null) {
                    $dx = $it['x'] - $prevX;
                    if ($dx > $columnSplitThreshold) {
                        $trimmedSeg = trim(preg_replace('/[ \t]+/', ' ', $segText) ?? $segText);
                        if ($trimmedSeg !== '' && $segStartX !== null) {
                            $coalesced[] = [
                                'x' => $segStartX,
                                'y' => $segY,
                                'text' => $trimmedSeg,
                            ];
                        }
                        $segStartX = null;
                        $segText = '';
                    }
                }

                if ($segStartX === null) {
                    if (trim($it['text']) === '') {
                        $prevX = $it['x'];
                        continue;
                    }
                    $segStartX = $it['x'];
                }

                $segText .= $it['text'];
                $prevX = $it['x'];
            }

            $trimmedSeg = trim(preg_replace('/[ \t]+/', ' ', $segText) ?? $segText);
            if ($trimmedSeg !== '' && $segStartX !== null) {
                $coalesced[] = [
                    'x' => $segStartX,
                    'y' => $segY,
                    'text' => $trimmedSeg,
                ];
            }
        }

        return $coalesced;
    }

    /**
     * Ensure descending Y always corresponds to top-to-bottom reading order on a page.
     * Uses real vertical reading-order anchors FIRST so negative Y coordinates that are
     * already in descending order (e.g. header=-100, D1=-150, D2=-250) are never flipped upside-down.
     *
     * @param  list<array{x: float, y: float, text: string}>  $tokens
     * @return list<array{x: float, y: float, text: string}>
     */
    protected function normalizePageCoordinateOrientation(array $tokens): array
    {
        if (count($tokens) < 2) {
            return $tokens;
        }

        $negativeCount = 0;
        $headerY = null;
        $topHeadingY = null;
        $footerY = null;
        $day1Y = null;
        $day2Y = null;
        $day3Y = null;
        $day4Y = null;
        $slot1Y = null;
        $slot2Y = null;

        foreach ($tokens as $tok) {
            if ($tok['y'] < -1.0) {
                $negativeCount++;
            }
            $t = trim($tok['text']);
            if ($headerY === null && preg_match('/^(?:Story\s*1|Theme|Pillar|Finalized\s+Reel|0[-–]3s\s+Hook|Day\s*[&\/]\s*Date|Day\s*&|Recommended\s+Cover|Content\s+Pillar|Swatch\s+Role)/i', $t)) {
                $headerY = $tok['y'];
            }
            if ($topHeadingY === null && preg_match('/^(?:Part\s*[1-4]\b|Section\s*[1-4]\b|[1-4]\.\s*(?:Brand\s+Color|Video\s+Motion|Finalized|Locked\s+Cover)|Approved\s+Visual\s+Reference|Compliance\b|30-Day\b)/i', $t)) {
                $topHeadingY = $tok['y'];
            }
            if (preg_match('/\bPage\s+\d+\s+of\s+\d+\b/i', $t)) {
                $footerY = $tok['y'];
            }
            if ($day1Y === null && preg_match('/^(?:Day\s*1\b|D1(?:\b|\d{2}\s))/i', $t)) {
                $day1Y = $tok['y'];
            }
            if ($day2Y === null && preg_match('/^(?:Day\s*2\b|D2(?:\b|\d{2}\s))/i', $t)) {
                $day2Y = $tok['y'];
            }
            if ($day3Y === null && preg_match('/^(?:Day\s*3\b|D3(?:\b|\d{2}\s))/i', $t)) {
                $day3Y = $tok['y'];
            }
            if ($day4Y === null && preg_match('/^(?:Day\s*4\b|D4(?:\b|\d{2}\s))/i', $t)) {
                $day4Y = $tok['y'];
            }
            if ($slot1Y === null && preg_match('/^S1\b/i', $t)) {
                $slot1Y = $tok['y'];
            }
            if ($slot2Y === null && preg_match('/^S2\b/i', $t)) {
                $slot2Y = $tok['y'];
            }
        }

        // Evaluate ordered pairs (expectedTopY vs expectedBottomY):
        //   topY > bottomY + 5 => already descending (top-to-bottom), do NOT invert
        //   topY < bottomY - 5 => ascending (top-to-bottom), MUST invert
        $pairs = [
            [$topHeadingY, $footerY],
            [$headerY, $footerY],
            [$headerY, $day1Y],
            [$headerY, $day2Y],
            [$day1Y, $day2Y],
            [$day2Y, $day3Y],
            [$day3Y, $day4Y],
            [$slot1Y, $slot2Y],
        ];

        $descendingVotes = 0;
        $ascendingVotes = 0;
        foreach ($pairs as [$topY, $bottomY]) {
            if ($topY === null || $bottomY === null) {
                continue;
            }
            if ($topY > $bottomY + 5.0) {
                $descendingVotes++;
            } elseif ($topY < $bottomY - 5.0) {
                $ascendingVotes++;
            }
        }

        $invertY = false;
        if ($ascendingVotes > $descendingVotes) {
            $invertY = true;
        } elseif ($descendingVotes > 0) {
            $invertY = false;
        } else {
            // Stream-order fallback: check first vs last token Y before falling back to negative-Y heuristic
            $firstY = $tokens[0]['y'];
            $lastY = $tokens[count($tokens) - 1]['y'];
            if ($firstY > $lastY + 25.0) {
                $invertY = false;
            } elseif ($firstY < $lastY - 25.0) {
                $invertY = true;
            } elseif ($negativeCount > count($tokens) * 0.6) {
                $invertY = true;
            }
        }

        if (! $invertY) {
            return $tokens;
        }

        return array_map(static function (array $tok): array {
            $tok['y'] = -$tok['y'];

            return $tok;
        }, $tokens);
    }

    /**
     * Group a page's positioned tokens into visual horizontal lines (top-to-bottom, left-to-right).
     *
     * @param  list<array{x: float, y: float, text: string}>  $tokens
     * @return list<array{y: float, tokens: list<array{x: float, y: float, text: string}>, text: string}>
     */
    protected function groupTokensIntoLines(array $tokens, float $yTolerance = 3.5): array
    {
        if (empty($tokens)) {
            return [];
        }

        $sorted = $tokens;
        usort($sorted, static function (array $a, array $b): int {
            if (abs($a['y'] - $b['y']) > 0.01) {
                return $b['y'] <=> $a['y']; // Descending Y = top to bottom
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

        $filtered = [];
        foreach ($lines as $line) {
            usort($line['tokens'], static fn (array $a, array $b): int => $a['x'] <=> $b['x']);
            $lineText = $this->joinLineTokens($line['tokens']);
            if ($lineText === '' || $this->isPageNumberLine($lineText)) {
                continue;
            }
            $line['text'] = $lineText;
            $filtered[] = $line;
        }

        return $filtered;
    }

    /**
     * Join tokens on the same visual line into readable text without introducing spurious spaces.
     *
     * @param  list<array{x: float, y: float, text: string}>  $lineTokens
     */
    protected function joinLineTokens(array $lineTokens): string
    {
        if (empty($lineTokens)) {
            return '';
        }

        $out = '';
        $prevRaw = '';

        foreach ($lineTokens as $tok) {
            $raw = $tok['text'];
            $trimmed = trim($raw);
            if ($trimmed === '') {
                continue;
            }

            if ($out === '') {
                $out = $trimmed;
                $prevRaw = $raw;
                continue;
            }

            $noSpaceBefore = preg_match('/^[,.;:!?\)\]\}\/]/', $trimmed) === 1;
            $noSpaceAfter = preg_match('/[\(\[\{\/]$/', $out) === 1;
            $prevEndedSpace = preg_match('/\s$/', $prevRaw) === 1;
            $currStartedSpace = preg_match('/^\s/', $raw) === 1;

            if ($prevEndedSpace || $currStartedSpace) {
                $out .= ' ' . $trimmed;
            } elseif ($noSpaceBefore || $noSpaceAfter) {
                $out .= $trimmed;
            } else {
                $out .= ' ' . $trimmed;
            }

            $prevRaw = $raw;
        }

        return trim(preg_replace('/[ \t]+/', ' ', $out) ?? $out);
    }

    /**
     * @param  list<list<array{x: float, y: float, text: string}>>  $pagesTokens
     */
    protected function buildVisualTextFromPages(array $pagesTokens): string
    {
        $pageTexts = [];
        foreach ($pagesTokens as $tokens) {
            $lines = $this->groupTokensIntoLines($tokens);
            $strs = array_map(static fn (array $l): string => $l['text'], $lines);
            $joined = trim(implode("\n", $strs));
            if ($joined !== '') {
                $pageTexts[] = $joined;
            }
        }

        return trim(implode("\n\n", $pageTexts));
    }

    protected function tryPdftotextFallback(string $filePath): ?string
    {
        if (! function_exists('proc_open')) {
            return null;
        }

        $cmd = ['pdftotext', '-layout', $filePath, '-'];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        try {
            $proc = @proc_open($cmd, $descriptors, $pipes);
            if (! is_resource($proc)) {
                return null;
            }
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);

            return ($code === 0 && is_string($stdout)) ? $stdout : null;
        } catch (Throwable) {
            return null;
        }
    }

    // =========================================================================
    // SMART AUTO-DETECTION (BRAND & PLAN TYPE)
    // =========================================================================

    public function detectBrand(string $text): string
    {
        $lower = mb_strtolower($text);

        $ritualsScore = 0;
        $salonScore = 0;

        $ritualsWeights = [
            'laleen rituals' => 12,
            'apricot ritual' => 6,
            'hunza' => 6,
            '4-story' => 5,
            'pkt' => 5,
            'pre-launch warm-up' => 4,
            'official launch & sales push' => 4,
            'pakistan' => 4,
            'pkr' => 4,
            'waitlist' => 3,
            'rituals' => 3,
            'e-commerce' => 2,
            'ecommerce' => 2,
        ];

        $salonWeights = [
            'laleen beauty salon' => 12,
            'old airport' => 6,
            'al wakrah' => 6,
            '5-story' => 5,
            'qar' => 5,
            'wakrah' => 4,
            'doha' => 4,
            'beauty salon' => 4,
            'salon' => 2,
        ];

        foreach ($ritualsWeights as $kw => $w) {
            if (str_contains($lower, $kw)) {
                $ritualsScore += $w;
            }
        }

        foreach ($salonWeights as $kw => $w) {
            if (str_contains($lower, $kw)) {
                $salonScore += $w;
            }
        }

        return $ritualsScore > $salonScore
            ? ContentCalendarBrand::RITUALS
            : ContentCalendarBrand::SALON;
    }

    public function detectPlanType(string $text): string
    {
        $lower = mb_strtolower($text);

        // Decisive strong Reel document headers / structures (even if "Story" appears incidentally in a caption)
        $strongReelSignals = 0;
        foreach ([
            'reel content plan',
            'finalized reel calendar',
            '0-3s hook',
            'locked cover schedule',
            'core concept, asset',
            'reels posting plan',
            'ig cover lockup',
            'final ig cover',
            'recommended cover image',
            'dm cta',
        ] as $kw) {
            if (str_contains($lower, $kw)) {
                $strongReelSignals++;
            }
        }

        // Decisive strong Story plan headers / structures
        $strongStorySignals = 0;
        foreach ([
            '5-story daily content plan',
            '4-story daily content plan',
            '5-story plan',
            '4-story plan',
            '30-day 5-story',
            '30-day 4-story',
            '30-day story content plan',
            's1 11:30 am',
            's1 · 11:30 am',
            's2 3:00 pm',
            's3 6:30 pm',
        ] as $kw) {
            if (str_contains($lower, $kw)) {
                $strongStorySignals++;
            }
        }

        // Story 1 + Story 2 + Story 3 + Story 4 table columns
        $hasFourStoryCols = str_contains($lower, 'story 1')
            && str_contains($lower, 'story 2')
            && str_contains($lower, 'story 3')
            && str_contains($lower, 'story 4');

        if ($hasFourStoryCols) {
            $strongStorySignals += 3;
        }

        if ($strongReelSignals >= 1 && $strongStorySignals === 0) {
            return ContentCalendarBrand::PLAN_REELS;
        }

        if ($strongStorySignals >= 1 && $strongReelSignals === 0) {
            return ContentCalendarBrand::PLAN_STORIES;
        }

        $storiesScore = $strongStorySignals * 4;
        $reelsScore = $strongReelSignals * 5;

        foreach (['5-story', '4-story', 'story plan', 'stories plan', '11:30 am', '11:00 am', 'engagement sticker', 'stack:'] as $kw) {
            if (str_contains($lower, $kw)) {
                $storiesScore += 2;
            }
        }

        foreach (['reels plan', 'reel calendar', 'cover lockup', 'asset:', '.mp4'] as $kw) {
            if (str_contains($lower, $kw)) {
                $reelsScore += 3;
            }
        }

        if (preg_match('/\bD1\b.{0,35}\b(?:jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)\b/is', $text)) {
            $reelsScore += 5;
        }
        if (preg_match('/\bV:\s*.+\bT:\s*/is', $text)) {
            $reelsScore += 5;
        }

        return $reelsScore > $storiesScore
            ? ContentCalendarBrand::PLAN_REELS
            : ContentCalendarBrand::PLAN_STORIES;
    }

    protected function inferStartYear(string $text, ?string $targetMonth = null): int
    {
        if (preg_match('/\b(?:jan|feb|mar|apr|may|jun|jul|aug|sep|sept|oct|nov|dec)[a-z]*\s+(20\d{2})\b/i', $text, $m)) {
            return (int) $m[1];
        }
        if (preg_match('/\b(202\d|203\d)\b/', $text, $m)) {
            return (int) $m[1];
        }
        if ($targetMonth !== null && preg_match('/^(\d{4})-\d{2}$/', $targetMonth, $tm)) {
            return (int) $tm[1];
        }

        return (int) Carbon::now('Asia/Qatar')->year;
    }

    // =========================================================================
    // TEXT SANITIZATION & BROKEN-TOKEN REJOINING
    // =========================================================================

    protected function cleanTokenString(string $raw): string
    {
        $s = str_replace(["\u{00A0}", "\u{200B}", "\u{FEFF}"], ' ', $raw);
        $s = str_replace(["\u{2018}", "\u{2019}"], "'", $s);
        $s = str_replace(["\u{201C}", "\u{201D}"], '"', $s);
        $s = str_replace(["\u{2013}", "\u{2014}"], '-', $s);

        return $s;
    }

    protected function isPageNumberLine(string $trimmed): bool
    {
        if (preg_match('/^(?:page\s+\d+(?:\s*(?:of|\/)\s*\d+)?|\d+\s*\/\s*\d+|-\s*\d+\s*-)$/i', $trimmed) === 1) {
            return true;
        }

        // Running document footer lines ending with "Page N of M" (e.g. "Laleen Beauty Salon · Old Airport & Al Wakrah, Doha Page 3 of 5")
        return preg_match('/\bpage\s+\d+\s+of\s+\d+\s*$/i', $trimmed) === 1;
    }

    protected function normalizeText(string $raw): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $raw);
        $text = $this->cleanTokenString($text);

        $lines = explode("\n", $text);
        $cleaned = [];
        foreach ($lines as $line) {
            $trimmed = trim(preg_replace('/[ \t]+/', ' ', $line) ?? $line);
            if ($this->isPageNumberLine($trimmed)) {
                continue;
            }
            $cleaned[] = $trimmed;
        }

        return trim(implode("\n", $cleaned));
    }

    /**
     * Rejoin wrapped video/image filenames and split uppercase CTA words broken across PDF line wraps.
     *
     * Examples:
     *   - "ultimate_transformation_mas\nter_60fps.mp4" -> "ultimate_transformation_master_60fps.mp4"
     *   - "laleen_giveaway_master_60fp\ns.mp4"          -> "laleen_giveaway_master_60fps.mp4"
     *   - "00_FINAL_INSPIRE_MAKEUP_REA\nDY.mp4"        -> "00_FINAL_INSPIRE_MAKEUP_READY.mp4"
     *   - "makeup_transformation_maste\nr_60fps.mp4"   -> "makeup_transformation_master_60fps.mp4"
     *   - "GIVEAW\nAY"                                 -> "GIVEAWAY"
     */
    public function rejoinBrokenPdfTokens(string $text): string
    {
        $out = str_replace(["\r\n", "\r"], "\n", $text);

        // 1. Iteratively rejoin filenames broken across line wraps (handles 1 or more wraps in one filename)
        for ($pass = 0; $pass < 4; $pass++) {
            $before = $out;

            // e.g. "ultimate_transformation_mas\nter_60fps.mp4" or "laleen_giveaway_master_60fp\ns.mp4"
            $out = preg_replace(
                '/([A-Za-z0-9][A-Za-z0-9_-]{2,})\s*\n\s*([A-Za-z0-9_-]*\.(?:mp4|mov|m4v|png|jpg|jpeg|webp))\b/i',
                '$1$2',
                $out
            ) ?? $out;

            // e.g. "00_FINAL_INSPIRE_MAKEUP_\nREADY.mp4" or "prefix_part_\nmid_part" where first part ends with underscore
            $out = preg_replace(
                '/([A-Za-z0-9][A-Za-z0-9_-]*_)\s*\n\s*([A-Za-z0-9_-]{2,})/i',
                '$1$2',
                $out
            ) ?? $out;

            // e.g. "file_name.\nmp4"
            $out = preg_replace(
                '/([A-Za-z0-9_-]{3,}\.)\s*\n\s*(mp4|mov|m4v|png|jpg|jpeg|webp)\b/i',
                '$1$2',
                $out
            ) ?? $out;

            if ($out === $before) {
                break;
            }
        }

        // 2. Rejoin broken uppercase words split across a line wrap (e.g. "GIVEAW\nAY" -> "GIVEAWAY")
        $out = preg_replace_callback(
            '/\b([A-Z]{3,})\s*\n\s*([A-Z]{1,6})\b/',
            static function (array $m): string {
                $first = $m[1];
                $second = $m[2];
                if (in_array($first, ['COMMENT', 'REPLY', 'SEND', 'SAVE', 'SHARE', 'FOLLOW', 'MESSAGE'], true)
                    || in_array($second, self::STANDALONE_UPPER_WORDS, true)) {
                    return $m[0];
                }

                return $first . $second;
            },
            $out
        ) ?? $out;

        // 3. Rejoin hyphenated compound words broken across a line wrap (e.g. "Self-\nCare" -> "Self-Care", "color-\nmatched" -> "color-matched")
        $out = preg_replace('/([A-Za-z0-9])-\s*\n\s*([A-Za-z])/', '$1-$2', $out) ?? $out;

        return $out;
    }

    /**
     * Repair an already-extracted Asset filename if it still contains a mid-filename space
     * (e.g., "ultimate_transformation_mas ter_60fps.mp4" -> "ultimate_transformation_master_60fps.mp4").
     */
    protected function cleanAssetFilename(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $clean = $this->rejoinBrokenPdfTokens($raw);
        $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? $clean);

        // If an underscore-based filename was split by a single space before its extension tail, rejoin it
        for ($i = 0; $i < 3; $i++) {
            $next = preg_replace(
                '/([A-Za-z0-9_-]*_[A-Za-z0-9_-]+)\s+([A-Za-z0-9_-]*\.(?:mp4|mov|m4v|png|jpg|jpeg|webp))\b/i',
                '$1$2',
                $clean
            ) ?? $clean;
            if ($next === $clean) {
                break;
            }
            $clean = $next;
        }

        // Also handle trailing dot space: "clip_final. mp4"
        $clean = preg_replace('/([A-Za-z0-9_-]+)\.\s+(mp4|mov|m4v|png|jpg|jpeg|webp)\b/i', '$1.$2', $clean) ?? $clean;

        // If there is a clean filename token inside prose like "ultimate_transformation_master_60fps.mp4 (Old Airport)",
        // extract the exact filename when the remainder is branch info, otherwise keep clean value
        if (preg_match('/\b([A-Za-z0-9][A-Za-z0-9_-]*\.(?:mp4|mov|m4v|png|jpg|jpeg|webp))\b/i', $clean, $fm)) {
            return $fm[1];
        }

        $clean = trim($clean, " \t\n\r|;,");

        return $clean !== '' ? $clean : null;
    }

    /**
     * Repair wrapped uppercase CTA keywords even when flattened to spaces (e.g. 'DM "GIVEAW AY"' -> 'DM "GIVEAWAY"').
     */
    protected function cleanDmCta(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $clean = $this->rejoinBrokenPdfTokens($raw);
        $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? $clean);

        // Rejoin split uppercase word inside quotes or right after DM/Comment (e.g. "GIVEAW AY" -> "GIVEAWAY")
        $clean = preg_replace_callback(
            '/(["\']|\bDM\s+|\bComment\s+)([A-Z]{3,})\s+([A-Z]{1,5})(?=["\']|\s|$|[.,!])/',
            static function (array $m): string {
                if (in_array($m[3], self::STANDALONE_UPPER_WORDS, true)) {
                    return $m[0];
                }

                return $m[1] . $m[2] . $m[3];
            },
            $clean
        ) ?? $clean;

        $clean = trim($clean, " \t\n\r|;");

        return $clean !== '' ? $clean : null;
    }

    // =========================================================================
    // COLUMN BOUNDARY COMPUTATION FOR COORDINATE TABLES
    // =========================================================================

    /**
     * Compute X boundaries `[b_0, b_1, ..., b_{k-1}]` from detected column header X positions.
     * Supports both left-aligned and centered table headers automatically using page body token X distribution.
     *
     * @param  list<float>  $headerXs  Sorted ascending header start X coordinates
     * @param  list<array{x: float, y: float, text: string}>  $bodyTokens
     * @return list<float>
     */
    protected function computeColumnBoundaries(array $headerXs, array $bodyTokens): array
    {
        $n = count($headerXs);
        if ($n === 0) {
            return [];
        }

        $bounds = [-INF];
        for ($c = 1; $c < $n; $c++) {
            $prevHx = $headerXs[$c - 1];
            $currHx = $headerXs[$c];
            $span = max(1.0, $currHx - $prevHx);

            // Inspect body token X positions between prevHx and currHx + 10
            $nearHeader = [];
            $between = [];
            foreach ($bodyTokens as $tok) {
                $tx = $tok['x'];
                if ($tx >= $currHx - 8.0 && $tx <= $currHx + 10.0) {
                    $nearHeader[] = $tx;
                }
                if ($tx > $prevHx + 6.0 && $tx < $currHx + 6.0) {
                    $between[] = $tx;
                }
            }

            if (! empty($nearHeader)) {
                // Left-aligned column: cell text starts right around currHx
                $minCluster = min($nearHeader);
                $candidate = $minCluster - 3.5;
                $bounds[] = max($prevHx + 4.0, min($currHx - 1.5, $candidate));
            } elseif (count($between) >= 2) {
                // Centered header: find the widest horizontal gutter in token starts
                sort($between);
                $bestGap = 0.0;
                $bestMid = ($prevHx + $currHx) / 2.0;
                for ($i = 1; $i < count($between); $i++) {
                    $gap = $between[$i] - $between[$i - 1];
                    if ($gap > $bestGap) {
                        $bestGap = $gap;
                        $bestMid = ($between[$i - 1] + $between[$i]) / 2.0;
                    }
                }
                $bounds[] = $bestGap >= 12.0 ? $bestMid : ($currHx - min(18.0, $span * 0.28));
            } else {
                // Default slight left margin before column header X
                $bounds[] = max($prevHx + 4.0, $currHx - min(8.0, $span * 0.15));
            }
        }

        return $bounds;
    }

    /**
     * Resolve which column index (`0..k-1`) an X coordinate belongs to.
     *
     * @param  list<float>  $bounds
     */
    protected function resolveColumnIndex(float $x, array $bounds): int
    {
        $idx = 0;
        $count = count($bounds);
        for ($c = 1; $c < $count; $c++) {
            if ($x >= $bounds[$c]) {
                $idx = $c;
            } else {
                break;
            }
        }

        return $idx;
    }

    // =========================================================================
    // FORMAT 3 (COORDINATE-AWARE) — LALEEN RITUALS 30-DAY 4-STORY 6-COLUMN TABLE
    // =========================================================================

    /**
     * Extract all 30 days × 4 stories (120/120) and full multi-line themes from the
     * 6-column Laleen Rituals PDF table anchored to (`Day`, `Theme`, `Story 1`, `Story 2`, `Story 3`, `Story 4`).
     *
     * @param  list<list<array{x: float, y: float, text: string}>>  $pagesTokens
     * @return array<string, mixed>|null
     */
    protected function parseRitualsStoriesFromCoordinates(array $pagesTokens, int $startYear): ?array
    {
        $defaults = ContentCalendarBrand::meta(ContentCalendarBrand::RITUALS)['default_slot_times'];
        $activeBounds = null;
        $activeSlotTimes = $defaults;
        $currentPhase = null;

        /** @var list<array{day_number: int, phase: ?string, cols: array<int, list<string>>}> $rawRows */
        $rawRows = [];
        $currentRow = null;

        foreach ($pagesTokens as $pageTokens) {
            $lines = $this->groupTokensIntoLines($pageTokens, 4.0);
            $lineCount = count($lines);

            // Detect 6-column header on this page (Story 1 .. Story 4)
            $headerLineIdx = null;
            $skipLineIndices = [];

            for ($i = 0; $i < $lineCount; $i++) {
                $line = $lines[$i];
                $detected = $this->detectRitualsHeaderColumns($line['tokens']);
                if ($detected === null && $i + 1 < $lineCount && abs($lines[$i]['y'] - $lines[$i + 1]['y']) <= 18.0) {
                    $combinedTokens = array_merge($line['tokens'], $lines[$i + 1]['tokens']);
                    $detected = $this->detectRitualsHeaderColumns($combinedTokens);
                    if ($detected !== null) {
                        $skipLineIndices[$i + 1] = true;
                    }
                }

                if ($detected !== null) {
                    $headerLineIdx = $i;
                    $skipLineIndices[$i] = true;

                    // Collect body tokens below the header to calibrate exact left-aligned vs centered bounds
                    $bodyTokens = [];
                    for ($k = $i + 1; $k < $lineCount; $k++) {
                        if (isset($skipLineIndices[$k])) {
                            continue;
                        }
                        foreach ($lines[$k]['tokens'] as $bt) {
                            $bodyTokens[] = $bt;
                        }
                    }

                    $activeBounds = $this->computeColumnBoundaries($detected['xs'], $bodyTokens);

                    // Check if header or immediate sub-header line specifies explicit slot times
                    $timeSearchLine = $line['text'];
                    if ($i + 1 < $lineCount && preg_match('/\d{1,2}:\d{2}\s*(?:AM|PM)/i', $lines[$i + 1]['text']) && ! preg_match('/\bDay\s+\d+\b/i', $lines[$i + 1]['text'])) {
                        $timeSearchLine .= ' ' . $lines[$i + 1]['text'];
                        $skipLineIndices[$i + 1] = true;
                    }
                    if (preg_match_all('/\d{1,2}:\d{2}\s*(?:AM|PM)(?:\s*PKT)?/i', $timeSearchLine, $tm) && count($tm[0]) >= 4) {
                        for ($s = 1; $s <= 4; $s++) {
                            $activeSlotTimes[$s] = strtoupper(trim(preg_replace('/\s+/', ' ', $tm[0][$s - 1]) ?? $tm[0][$s - 1]));
                        }
                    }

                    break;
                }
            }

            if ($activeBounds === null) {
                // Still track Phase banners that appear on intro pages before the first table
                foreach ($lines as $line) {
                    if (preg_match('/^\s*(Phase\s*[12]\s*[:\-]\s*.+)$/i', $line['text'], $pm)) {
                        $currentPhase = trim($pm[1]);
                    }
                }
                continue;
            }

            for ($i = 0; $i < $lineCount; $i++) {
                if (isset($skipLineIndices[$i])) {
                    continue;
                }
                if ($headerLineIdx !== null && $i < $headerLineIdx) {
                    // Check for Phase banner above the table header on this page
                    if (preg_match('/^\s*(Phase\s*[12]\s*[:\-]\s*.+)$/i', $lines[$i]['text'], $pm)) {
                        $currentPhase = trim($pm[1]);
                    }
                    continue;
                }

                $line = $lines[$i];
                $fullLineText = trim($line['text']);
                if ($fullLineText === '') {
                    continue;
                }

                // Skip repeated header rows mid-page
                if ($this->detectRitualsHeaderColumns($line['tokens']) !== null) {
                    continue;
                }
                if (preg_match('/^(?:Day\s+Theme\s+Story\s*1|11:00\s*AM.*2:30\s*PM.*6:00\s*PM)/i', $fullLineText)) {
                    continue;
                }

                // Detect full-width Phase banner between rows
                if (preg_match('/^\s*(Phase\s*[12]\s*[:\-]\s*.+)$/i', $fullLineText, $pm)) {
                    if ($currentRow !== null) {
                        $rawRows[] = $currentRow;
                        $currentRow = null;
                    }
                    $currentPhase = trim($pm[1]);
                    continue;
                }

                // Skip running document title headers or appendix divider headings
                if (preg_match('/^(?:Laleen\s+Rituals\b.*Plan|Part\s*\d+\s*[:\-]|Table\s+of\s+Contents|Daily\s+Posting\s+Schedule|Summary\s+of\s+Templates)/i', $fullLineText)) {
                    continue;
                }

                // Bucket tokens on this line into the 6 columns
                $colTokens = [[], [], [], [], [], []];
                foreach ($line['tokens'] as $tok) {
                    $cIdx = $this->resolveColumnIndex($tok['x'], $activeBounds);
                    $colTokens[$cIdx][] = $tok;
                }

                $colTexts = [];
                for ($c = 0; $c < 6; $c++) {
                    $colTexts[$c] = $this->joinLineTokens($colTokens[$c]);
                }

                // Check if Col 0 anchors a new Day N row
                if (preg_match('/^\s*Day\s+(\d{1,2})\b/i', $colTexts[0], $dm)) {
                    if ($currentRow !== null) {
                        $rawRows[] = $currentRow;
                    }
                    $dayNum = (int) $dm[1];
                    $currentRow = [
                        'day_number' => $dayNum,
                        'phase' => $currentPhase,
                        'cols' => [[], [], [], [], [], []],
                    ];
                }

                if ($currentRow !== null) {
                    for ($c = 0; $c < 6; $c++) {
                        if ($colTexts[$c] !== '') {
                            $currentRow['cols'][$c][] = $colTexts[$c];
                        }
                    }
                }
            }
        }

        if ($currentRow !== null) {
            $rawRows[] = $currentRow;
        }

        if (empty($rawRows)) {
            return null;
        }

        $days = [];
        $seenDayNumbers = [];
        $duplicatesSkipped = 0;
        $notes = [];
        $prevDate = null;

        foreach ($rawRows as $row) {
            $dayNum = (int) $row['day_number'];
            if ($dayNum < 1 || $dayNum > 31) {
                continue;
            }

            if (isset($seenDayNumbers[$dayNum])) {
                $duplicatesSkipped++;
                continue;
            }
            $seenDayNumbers[$dayNum] = true;

            $col0Text = trim(implode(' ', $row['cols'][0]));
            $rawDate = '';
            if (preg_match('/(\d{1,2}\s+(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*(?:\s+\d{4})?|(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*\s+\d{1,2}(?:,?\s+\d{4})?)/i', $col0Text, $dateM)) {
                $rawDate = trim($dateM[1]);
            }

            $scheduledDate = $this->resolveDateWithRollover($rawDate, $startYear, $prevDate, $dayNum);

            $theme = trim(preg_replace('/\s+/', ' ', implode(' ', $row['cols'][1])) ?? '');
            $theme = trim($theme, " \t\n\r-:|");

            $phase = $row['phase'];
            if ($phase === null || $phase === '') {
                $phase = $dayNum <= 14
                    ? 'Phase 1: Pre-Launch Warm-Up & Waitlist'
                    : 'Phase 2: Official Launch & Sales Push';
            }

            $slots = [];
            $dayDmKeyword = null;
            for ($s = 1; $s <= 4; $s++) {
                $cellText = trim(implode("\n", $row['cols'][$s + 1]));
                if ($cellText === '') {
                    continue;
                }
                $parsedSlot = $this->parseRitualsStoryCell($cellText, $s, $activeSlotTimes[$s] ?? $defaults[$s], $phase);
                if ($dayDmKeyword === null && ! empty($parsedSlot['dm_keyword'])) {
                    $dayDmKeyword = $parsedSlot['dm_keyword'];
                }
                $slots[] = $parsedSlot;
            }

            $days[] = [
                'day_number' => $dayNum,
                'scheduled_date' => $scheduledDate->toDateString(),
                'phase' => $phase,
                'theme' => $theme !== '' ? $theme : "Day {$dayNum} Stories",
                'stack_code' => null,
                'dm_keyword' => $dayDmKeyword,
                'slots' => $slots,
            ];
        }

        if ($duplicatesSkipped > 0) {
            $notes[] = 'Skipped ' . $duplicatesSkipped . ' duplicate day ' . ($duplicatesSkipped === 1 ? 'block' : 'blocks') . ' found later in PDF';
        }

        $itemsCount = array_sum(array_map(static fn (array $d): int => count($d['slots']), $days));
        [$rangeStart, $rangeEnd] = $this->computeDateRange($days);

        return [
            'days' => $days,
            'reels' => [],
            'days_count' => count($days),
            'items_count' => $itemsCount,
            'duplicates_skipped' => $duplicatesSkipped,
            'date_range_start' => $rangeStart,
            'date_range_end' => $rangeEnd,
            'notes' => $notes,
        ];
    }

    /**
     * Detect the 6-column Rituals table header (`Day`, `Theme`, `Story 1`, `Story 2`, `Story 3`, `Story 4`).
     *
     * @param  list<array{x: float, y: float, text: string}>  $tokens
     * @return array{xs: list<float>}|null
     */
    protected function detectRitualsHeaderColumns(array $tokens): ?array
    {
        $xDay = null;
        $xTheme = null;
        $xS = [1 => null, 2 => null, 3 => null, 4 => null];

        // Sort left-to-right and also look at merged adjacent pairs (in case "Story" and "1" are separate tokens)
        usort($tokens, static fn (array $a, array $b): int => $a['x'] <=> $b['x']);
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $t = trim($tokens[$i]['text']);
            $x = $tokens[$i]['x'];
            $pair = ($i + 1 < $count) ? trim($t . ' ' . trim($tokens[$i + 1]['text'])) : $t;

            if ($xDay === null && preg_match('/^Day\b/i', $t)) {
                $xDay = $x;
            }
            if ($xTheme === null && preg_match('/^Theme\b/i', $t)) {
                $xTheme = $x;
            }
            for ($s = 1; $s <= 4; $s++) {
                if ($xS[$s] === null && (preg_match('/^Story\s*' . $s . '\b/i', $t) || preg_match('/^Story\s*' . $s . '\b/i', $pair))) {
                    $xS[$s] = $x;
                }
            }
        }

        if ($xS[1] === null || $xS[2] === null || $xS[3] === null || $xS[4] === null) {
            return null;
        }

        if (! ($xS[1] < $xS[2] && $xS[2] < $xS[3] && $xS[3] < $xS[4])) {
            return null;
        }

        if ($xDay === null) {
            $xDay = max(0.0, $xS[1] - 120.0);
        }
        if ($xTheme === null || $xTheme <= $xDay || $xTheme >= $xS[1]) {
            $xTheme = $xDay + (($xS[1] - $xDay) * 0.42);
        }

        return [
            'xs' => [$xDay, $xTheme, $xS[1], $xS[2], $xS[3], $xS[4]],
        ];
    }

    /**
     * Parse a single Laleen Rituals Story cell (Story 1–Story 4):
     *   - Normalizes OCR/font lookalike template IDs followed by duration (11 -> 1I, 10 -> 1O, 41 -> 4I, 40 -> 4O)
     *   - Accepts Story 3's mixed template pool (3A-3C + 1B, 1C, 1E, 1F, 1K, 1N, 4I, etc.)
     *   - Cleanly separates template_code, duration, clean copy/review, and Story 4 Sticker CTA.
     *
     * @return array<string, mixed>
     */
    protected function parseRitualsStoryCell(string $cellText, int $slotNum, string $defaultTime, ?string $phase): array
    {
        $working = trim($this->rejoinBrokenPdfTokens($cellText));

        // Strip leading "Story N (time)" or standalone time prefix if repeated inside cell
        $scheduledTime = $defaultTime;
        if (preg_match('/^(?:(?:Story\s*|S)' . $slotNum . '\b\s*)?\(?\s*(\d{1,2}:\d{2}\s*(?:AM|PM)(?:\s*PKT)?)\s*\)?\s*[-:|·•]?\s*/iu', $working, $tm)) {
            $scheduledTime = strtoupper(trim(preg_replace('/\s+/', ' ', $tm[1]) ?? $tm[1]));
            $working = trim(substr($working, strlen($tm[0])));
        }

        // Normalize OCR/font lookalike template IDs when followed by a duration "(Xs...)":
        //   11 (13s...) -> 1I (13s...), 10 (14s...) -> 1O (14s...),
        //   41 (9s...)  -> 4I (9s...),  40 (14s...) -> 4O (14s...)
        $working = $this->normalizeRitualsTemplateLookalikes($working);

        // Extract Template Code + optional Duration (accepts any 1-4 + letter pool including Story 3 mixed pool)
        $templateCode = null;
        $duration = null;
        if (preg_match('/^(?:Template\s*:\s*)?([1-4][A-Z]{1,2})\s*\(\s*([^)\n]{2,40})\s*\)\s*[-:|·•]?\s*/u', $working, $tcm)) {
            $code = strtoupper($tcm[1]);
            $duration = trim(preg_replace('/\s+/', ' ', $tcm[2]) ?? $tcm[2]);
            $templateCode = "{$code} ({$duration})";
            $working = trim(substr($working, strlen($tcm[0])));
        } elseif (preg_match('/^(?:Template\s*:\s*)?([1-4][A-Z]{1,2})\b\s*[-:|·•]?\s*/u', $working, $tcm2)) {
            $templateCode = strtoupper($tcm2[1]);
            $working = trim(substr($working, strlen($tcm2[0])));
        }

        // Flatten internal newlines cleanly into single spaces after template extraction
        $working = trim(preg_replace('/\s+/', ' ', $working) ?? $working);

        // Extract Story 4 Sticker: CTA cleanly (removing it from body so zero duplication)
        $sticker = null;
        if (preg_match('/(?:Engagement\s+)?Sticker\s*:\s*(.+)$/iu', $working, $sm, PREG_OFFSET_CAPTURE)) {
            $sticker = trim($sm[1][0], " \t\n\r-|:");
            $working = trim(substr($working, 0, $sm[0][1]), " \t\n\r-|:");
        }

        // Extract Verified 5★ Review / Early Tester / Verified Buyer / Buyer Proof cleanly if present
        $review = null;
        if (preg_match('/((?:Verified\s*5\s*[★*☆]?(?:\s*Review)?|Early\s+Tester|Verified\s+Buyer|Buyer\s+Proof|Verified\s+Tester|Customer\s+Review)(?:\s*\([^)]+\))?\s*:\s*.+)$/iu', $working, $rm, PREG_OFFSET_CAPTURE)) {
            $review = trim($rm[1][0]);
            $working = trim(substr($working, 0, $rm[0][1]), " \t\n\r-|:");
        } elseif (preg_match('/(?:5★|5-Star|5\*)\s*Review\s*:\s*(.+)$/iu', $working, $rm2, PREG_OFFSET_CAPTURE)) {
            $review = trim($rm2[1][0]);
            $working = trim(substr($working, 0, $rm2[0][1]), " \t\n\r-|:");
        }

        // Extract explicit Footage: label if present
        $footage = null;
        if (preg_match('/\b(?:Footage|Visual)\s*:\s*(.+?)(?=\s+(?:Copy|On-Screen\s*Copy)\s*:|$)/iu', $working, $fm, PREG_OFFSET_CAPTURE)) {
            $footage = trim($fm[1][0], " \t\n\r-|:");
            $working = trim(substr($working, 0, $fm[0][1]) . ' ' . substr($working, $fm[0][1] + strlen($fm[0][0])));
        }

        // Strip explicit "Copy:" prefix if present
        $working = trim((string) preg_replace('/^(?:On-Screen\s*(?:Copy|Text)|Copy)\s*:\s*/iu', '', $working));
        $working = trim($working, " \t\n\r-|:");

        $dmKeyword = null;
        if (preg_match('/\bDM\s*[:"]?\s*([A-Z0-9_\-]{2,28})/i', $cellText, $dm)) {
            $candidate = strtoupper(trim($dm[1]));
            if (! in_array($candidate, ['US', 'TO', 'FOR', 'NOW', 'ME'], true)) {
                $dmKeyword = $candidate;
            }
        }

        $onScreenCopy = $working !== '' ? $working : null;
        if ($onScreenCopy !== null && $review !== null && $this->isDuplicateText($onScreenCopy, $review)) {
            $onScreenCopy = null;
        }

        return [
            'slot_number' => $slotNum,
            'scheduled_time' => $scheduledTime,
            'template_code' => $templateCode,
            'duration' => $duration,
            'footage_notes' => $footage !== '' ? $footage : null,
            'on_screen_copy' => $onScreenCopy,
            'review_or_proof' => $review !== '' ? $review : null,
            'sticker_or_cta' => $sticker !== '' ? $sticker : null,
            'dm_keyword' => $dmKeyword,
            'phase' => $phase,
        ];
    }

    /**
     * Normalize PDF OCR/font lookalike template IDs followed by a duration:
     *   - 11 (13s...) -> 1I (13s...)
     *   - 10 (14s...) -> 1O (14s...)
     *   - 41 (9s...)  -> 4I (9s...)
     *   - 40 (14s...) -> 4O (14s...)
     */
    public function normalizeRitualsTemplateLookalikes(string $text): string
    {
        $normalized = preg_replace(
            '/^(Template\s*:\s*)?([1-4])1(\s*\(\s*\d+\s*s[^)]*\))/i',
            '$1$2I$3',
            $text
        ) ?? $text;

        $normalized = preg_replace(
            '/^(Template\s*:\s*)?([1-4])0(\s*\(\s*\d+\s*s[^)]*\))/i',
            '$1$2O$3',
            $normalized
        ) ?? $normalized;

        return $normalized;
    }

    // =========================================================================
    // UNIFIED 30-DAY 5-STORY PLAN (SALON + RITUALS, QUIRK-HARDENED)
    // =========================================================================

    /**
     * Reconstruct clean page-ordered lines from coordinates for Unified 5-Story PDFs,
     * preserving wrapped Day banners and page-split multi-slot rows, then parse cleanly.
     *
     * @param  list<list<array{x: float, y: float, text: string}>>  $pagesTokens
     * @return array<string, mixed>|null
     */
    protected function parseSalonStoriesFromCoordinates(
        array $pagesTokens,
        int $startYear,
        string $brand = ContentCalendarBrand::SALON
    ): ?array {
        $reconstructedLines = [];

        foreach ($pagesTokens as $pageTokens) {
            $lines = $this->groupTokensIntoLines($pageTokens, 3.8);
            foreach ($lines as $line) {
                $t = trim($line['text']);
                if ($t === '') {
                    continue;
                }
                // Strip repeated table header lines that can split Day 16/19/28/29 across page breaks
                if ($this->isSalonStoryTableHeaderLine($t)) {
                    continue;
                }
                $reconstructedLines[] = $t;
            }
        }

        if (empty($reconstructedLines)) {
            return null;
        }

        $joined = $this->normalizeText(implode("\n", $reconstructedLines));
        $parsed = $this->parseSalonStoriesPlan($joined, $startYear, $brand);

        return $parsed['days_count'] > 0 ? $parsed : null;
    }

    protected function isSalonStoryTableHeaderLine(string $line): bool
    {
        return preg_match(
            '/^(?:Slot(?:\s*[&\/]\s*Time(?:\s*\([^)]+\))?)?\s*(?:Time\s+)?Template\b|Slot\s*Template\s*(?:Footage|Content|Details|What\'s\s+Inside)|Time\s+Template\s+Footage|Laleen\s+(?:Beauty\s+Salon|Rituals)\s*[-—–]\s*30-Day\s+[45]-Story)/i',
            $line
        ) === 1;
    }

    /**
     * Normalize PDF story-slot extraction quirks before splitting slots:
     *  - Missing/broken spaces between slot code & time: S23:00 PM -> S2 3:00 PM, S36:30 PM -> S3 6:30 PM,
     *    S49:30 PM -> S4 9:30 PM, S49 :30 PM -> S4 9:30 PM, S36 :30 PM -> S3 6:30 PM, S510:30 PM -> S5 10:30 PM
     *  - Reversed AM/PM across wrap: "PM S3 6:30" -> "S3 6:30 PM"
     *  - Mid-line merged slot boundaries: "... S4 9:30 PM ..." -> newline before S4
     */
    public function normalizeStorySlotText(string $raw): string
    {
        $out = str_replace(["\r\n", "\r"], "\n", $raw);

        // 1. Fix reversed "PM S3 6:30" / "AM S2 3:00" tokens (no trailing AM/PM)
        $out = preg_replace(
            '/\b(AM|PM)\s+S([1-5])\s*(\d{1,2})\s*:\s*(\d{2})(?!\s*(?:AM|PM)\b)/i',
            "\nS$2 $3:$4 $1",
            $out
        ) ?? $out;

        // 2. Fix fused slot + time with optional split colon:
        //    S111:30 AM, S23:00 PM, S36:30 PM, S49:30 PM, S49 :30 PM, S36 :30 PM, S510:30 PM
        $out = preg_replace_callback(
            '/(?<![A-Za-z0-9])S([1-5])\s*(\d{1,2})\s*:\s*(\d{2})\s*(AM|PM)\b/i',
            static function (array $m): string {
                return 'S' . $m[1] . ' ' . $m[2] . ':' . $m[3] . ' ' . strtoupper($m[4]);
            },
            $out
        ) ?? $out;

        // 3. Fix spaced colon in regular times ("9 :30 PM" -> "9:30 PM")
        $out = preg_replace('/\b(\d{1,2})\s*:\s*(\d{2})\s*(AM|PM)\b/i', '$1:$2 $3', $out) ?? $out;

        // 4. Split inline merged slots onto distinct lines when S[1-5] + time or S[1-5] + template code appears mid-line
        $out = preg_replace(
            '/([^\n])\s+(S[1-5]\s+(?:\d{1,2}:\d{2}\s*(?:AM|PM)|[1-5][A-D]\b))/i',
            "$1\n$2",
            $out
        ) ?? $out;

        // 5. Split inline "Day N (date)" headers that glued onto the end of a previous slot across a page break
        $monthAlt = '(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*';
        $out = preg_replace(
            '/([^\n])\s+(Day\s+\d{1,2}\s*(?:\(\s*(?:\d{1,2}\s+' . $monthAlt . '|' . $monthAlt . '\s+\d{1,2})\s*\)|[-:|·•]\s*(?:\d{1,2}\s+' . $monthAlt . '|' . $monthAlt . '\s+\d{1,2})))/iu',
            "$1\n$2",
            $out
        ) ?? $out;

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    protected function parseSalonStoriesPlan(
        string $text,
        int $startYear,
        string $brand = ContentCalendarBrand::SALON
    ): array {
        $defaults = ContentCalendarBrand::meta($brand)['default_slot_times'];
        $notes = [];
        $days = [];
        $seenDayNumbers = [];
        $duplicatesSkipped = 0;

        // Cut off Template Reference section (Salon "3. Locked 13-Template Reference" AND Rituals "3. Master Story System Template Reference (40 Locked Templates)")
        // so reference rows never bleed into Day 30
        $workingText = $text;
        if (preg_match('/(?:^|\n)\s*(?:(?:Section\s*\d+\b|\d+\s*[.:\-)])\s*(?:(?:Master\s+Story\s+System\s+|Locked\s+)?(?:\d+\-)?Template\s+Reference)|(?:Master\s+Story\s+System\s+|Locked\s+)(?:\d+\-)?Template\s+Reference)/iu', $workingText, $s3Cut, PREG_OFFSET_CAPTURE)) {
            $workingText = trim(substr($workingText, 0, $s3Cut[0][1]));
        }

        // Normalize missing-space slot anchors, reversed AM/PM, and glued Day headers
        $workingText = $this->normalizeStorySlotText($workingText);

        // Clean repeated table headers while tracking Week 1–4 theme banner offsets
        $cleanLines = [];
        foreach (explode("\n", $workingText) as $rawLine) {
            $t = trim($rawLine);
            if ($this->isSalonStoryTableHeaderLine($t)) {
                continue;
            }
            $cleanLines[] = $t;
        }
        $cleanText = implode("\n", $cleanLines);

        // Track Week 1..5 banners (with optional leading section number e.g. "2. Week 1 ...")
        $weekBanners = [];
        if (preg_match_all('/(?:^|\n)\s*(?:\d+\.\s*)?(Week\s*[1-5])\b[^\n]*/i', $cleanText, $wbMatches, PREG_OFFSET_CAPTURE)) {
            foreach ($wbMatches[0] as $idx => $wb) {
                $weekBanners[] = [
                    'offset' => $wb[1],
                    'label' => ucwords(strtolower(trim(preg_replace('/\s+/', ' ', $wbMatches[1][$idx][0]) ?? $wbMatches[1][$idx][0]))),
                ];
            }
        }

        // Locate every Day N header — tolerates optional weekday "(Sat, 26 Dec)", wrapped date "(5 Jan)",
        // split tables across page breaks (Days 16, 19, 28, 29), and wrapped theme/Stack/DM/Link lines
        $weekdayOpt = '(?:(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun)[a-z]*,?\s+)?';
        $dateFrag = '(?:\d{1,2}\s+(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*(?:\s+\d{4})?|(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*\s+\d{1,2}(?:,?\s+\d{4})?)';
        $pattern = '/(?:^|\n)\s*Day\s+(\d{1,2})\s*(?:\n\s*)?(?:\(\s*' . $weekdayOpt . '(' . $dateFrag . ')\s*\)|[-:|·•]\s*' . $weekdayOpt . '(' . $dateFrag . '))\s*(?:[-:|·•]\s*)?([^\n]*)/iu';
        preg_match_all($pattern, $cleanText, $matches, PREG_OFFSET_CAPTURE);

        $totalMatches = count($matches[0]);
        $prevDate = null;

        for ($i = 0; $i < $totalMatches; $i++) {
            $dayNum = (int) $matches[1][$i][0];
            if ($dayNum < 1 || $dayNum > 31) {
                continue;
            }

            $rawDate = trim((string) ($matches[2][$i][0] ?: $matches[3][$i][0]));
            $headerRest = trim((string) $matches[4][$i][0]);
            $matchOffset = $matches[0][$i][1];
            $blockStart = $matchOffset + strlen($matches[0][$i][0]);
            $blockEnd = ($i + 1 < $totalMatches) ? $matches[0][$i + 1][1] : strlen($cleanText);
            $blockBody = trim(substr($cleanText, $blockStart, $blockEnd - $blockStart));

            // Strip any trailing "Week N (Days ...) — ..." banner belonging to the NEXT day (never match prose like "WEEK 4 SHINE)")
            if (preg_match('/\n\s*(?:\d+\.\s*)?Week\s*[1-5]\s*(?:\([^)\n]+\)|[:\-—])[\s\S]*$/i', $blockBody, $tailWeek, PREG_OFFSET_CAPTURE)) {
                $blockBody = trim(substr($blockBody, 0, $tailWeek[0][1]));
            }

            if (isset($seenDayNumbers[$dayNum])) {
                $duplicatesSkipped++;
                continue;
            }
            $seenDayNumbers[$dayNum] = true;

            $weekLabel = null;
            foreach ($weekBanners as $wb) {
                if ($wb['offset'] <= $matchOffset) {
                    $weekLabel = $wb['label'];
                }
            }

            // Combine header line + any immediately wrapped theme/Stack/DM/Link lines before S1 / Story 1
            $preSlotText = $headerRest;
            $slotsBody = $blockBody;
            if (preg_match('/^(.*?)(?=(?:^|\n)\s*(?:S[1-5]\b|Story\s*[1-5]\b))/is', $blockBody, $preMatch)) {
                $extraHeader = trim($preMatch[1]);
                if ($extraHeader !== '') {
                    $preSlotText = trim($preSlotText . ' ' . preg_replace('/\s+/', ' ', $extraHeader));
                }
                $slotsBody = trim(substr($blockBody, strlen($preMatch[0])));
            }

            // Strip any table header row noise from $preSlotText BEFORE extracting Stack / DM / Link
            $preSlotText = trim((string) preg_replace('/\bSlot(?:\s*[&\/]\s*Time(?:\s*\([^)]+\))?)?\s*Template\b.*$/i', '', $preSlotText));

            $stackCode = null;
            if (preg_match('/(?:[·•|]\s*)?Stack\s*:\s*([0-9A-Za-z*()\s,+\/·•\-]{2,75}?)(?=\s*(?:[·•|]\s*)?(?:DM|Link|System|Sticker)\s*:|\s*$|\n)/iu', $preSlotText, $sm)) {
                $stackRaw = preg_replace('/[·•|]+/', ' ', $sm[1]) ?? $sm[1];
                $stackCode = trim(preg_replace('/\s+/', ' ', $stackRaw) ?? $stackRaw);
                $preSlotText = trim(str_replace($sm[0], ' ', $preSlotText));
            }

            $dmKeyword = null;
            if (preg_match('/(?:[·•|]\s*)?DM\s*:\s*([A-Za-z0-9_\-]{2,28})\b/iu', $preSlotText, $dm)) {
                $dmKeyword = strtoupper(trim($dm[1]));
                $preSlotText = trim(str_replace($dm[0], ' ', $preSlotText));
            } elseif (preg_match('/(?:[·•|]\s*)?Link\s*:\s*([A-Za-z0-9_\-\/\s]{2,36}?)(?=\s*(?:[·•|]|Stack\s*:|System\s*:|DM\s*:|Sticker\s*:)|$)/iu', $preSlotText, $lm)) {
                $dmKeyword = trim($lm[1]);
                $preSlotText = trim(str_replace($lm[0], ' ', $preSlotText));
            } elseif (preg_match('/(?:[·•|]\s*)?Sticker\s*:\s*([A-Za-z0-9_\-\/\s&]{2,42}?)(?=\s*(?:[·•|]|Stack\s*:|System\s*:|DM\s*:|Link\s*:)|$)/iu', $preSlotText, $stkM)) {
                $dmKeyword = trim($stkM[1]);
                $preSlotText = trim(str_replace($stkM[0], ' ', $preSlotText));
            }

            // Strip optional "System: /rituals-story" (even if line-wrapped as "/rituals- story") from theme
            $preSlotText = trim((string) preg_replace('/(?:[·•|]\s*)?System\s*:\s*\/?[A-Za-z0-9_\-\/]+(?:\s*-\s*[A-Za-z0-9_]+)?/iu', ' ', $preSlotText));

            // Strip any remaining table header noise or leading/trailing separators from theme
            $theme = trim((string) preg_replace('/\b(?:Slot|Time|Template|Footage|On-Screen Copy|Copy|Review|Sticker)\b.*$/i', '', $preSlotText));
            $theme = trim(preg_replace('/\s+/', ' ', $theme) ?? $theme);
            $theme = trim($theme, " \t\n\r-:|·•");

            $scheduledDate = $this->resolveDateWithRollover($rawDate, $startYear, $prevDate, $dayNum);
            $stackTokens = $stackCode ? array_values(array_filter(preg_split('/[\s,|\/·•]+/u', $stackCode) ?: [])) : [];

            $slots = $this->extractSalonStorySlots($slotsBody !== '' ? $slotsBody : $blockBody, $defaults, $stackTokens, $dmKeyword);

            $days[] = [
                'day_number' => $dayNum,
                'scheduled_date' => $scheduledDate->toDateString(),
                'phase' => $weekLabel,
                'theme' => $theme !== '' ? $theme : "Day {$dayNum} Stories",
                'stack_code' => $stackCode,
                'dm_keyword' => $dmKeyword,
                'slots' => $slots,
            ];
        }

        if ($duplicatesSkipped > 0) {
            $notes[] = 'Skipped ' . $duplicatesSkipped . ' duplicate day ' . ($duplicatesSkipped === 1 ? 'block' : 'blocks') . ' found later in PDF';
        }

        $itemsCount = array_sum(array_map(static fn (array $d): int => count($d['slots']), $days));
        [$rangeStart, $rangeEnd] = $this->computeDateRange($days);

        if (empty($days)) {
            $notes[] = 'No 5-Story day headers (e.g. "Day 1 (23 Dec) - Theme") were detected in this PDF.';
        }

        return [
            'days' => $days,
            'reels' => [],
            'days_count' => count($days),
            'items_count' => $itemsCount,
            'duplicates_skipped' => $duplicatesSkipped,
            'date_range_start' => $rangeStart,
            'date_range_end' => $rangeEnd,
            'notes' => $notes,
        ];
    }

    /**
     * Extract Unified S1–S5 slots with zero prefix bleed, zero S3 review duplication,
     * and automatic expansion of stacked/merged multi-slot PDF cells
     * (e.g., S4+S5 on Day 4, S2+S3 on Days 13–14, S3+S4+S5 on Day 20, S3+S4 on Day 21).
     *
     * @param  array<int, string>  $defaultTimes
     * @param  list<string>  $stackTokens
     * @return list<array<string, mixed>>
     */
    protected function extractSalonStorySlots(
        string $blockBody,
        array $defaultTimes,
        array $stackTokens,
        ?string $dayDmKeyword
    ): array {
        $blockBody = $this->normalizeStorySlotText($blockBody);

        // Match slot anchors S1..S5 or Story 1..Story 5 at line start (supporting single or dual TZ times e.g. "2:00 PM / 12:00 PM")
        $timeFrag = '\d{1,2}:\d{2}\s*(?:AM|PM)(?:\s*\/\s*\d{1,2}:\d{2}\s*(?:AM|PM))?(?:\s*(?:QAT|AST|PKT))?';
        $slotPattern = '/(?:^|\n)\s*(?:S|Story\s*)([1-5])\b(?:\s*(?:\n\s*)?[·•\-:|]?\s*\(?\s*(' . $timeFrag . ')\s*\)?)?\s*[·•\-:|]?\s*/iu';
        preg_match_all($slotPattern, $blockBody, $slotMatches, PREG_OFFSET_CAPTURE);

        $rawEntries = [];
        $count = count($slotMatches[0]);

        for ($j = 0; $j < $count; $j++) {
            $slotNum = (int) $slotMatches[1][$j][0];
            if ($slotNum < 1 || $slotNum > 5) {
                continue;
            }

            $rawTime = trim((string) $slotMatches[2][$j][0]);
            $startPos = $slotMatches[0][$j][1] + strlen($slotMatches[0][$j][0]);
            $endPos = ($j + 1 < $count) ? $slotMatches[0][$j + 1][1] : strlen($blockBody);
            $slotBody = trim(substr($blockBody, $startPos, $endPos - $startPos));

            // Stop cleanly at any section or week divider (including "3. Master Story System Template Reference")
            if (preg_match('/\n\s*(?:Phase\s*[12]\s*[:\-]|Part\s*\d+\s*[:\-]|Section\s*3\b|3\s*[.:\-)]\s*(?:Master\s+Story|Locked\s+)|(?:\d+\.\s*)?Week\s*[1-5]\b\s*[:\-—(&])/i', $slotBody, $cut, PREG_OFFSET_CAPTURE)) {
                $slotBody = trim(substr($slotBody, 0, $cut[0][1]));
            }

            if ($rawTime === '' && preg_match('/^[·•\-:|]?\s*\(?\s*(' . $timeFrag . ')\s*\)?\s*[·•\-:|]?\s*/iu', $slotBody, $tm)) {
                $rawTime = trim($tm[1]);
                $slotBody = trim(substr($slotBody, strlen($tm[0])));
            }

            $scheduledTime = $rawTime !== ''
                ? strtoupper(trim(preg_replace('/\s+/', ' ', $rawTime) ?? $rawTime))
                : ($defaultTimes[$slotNum] ?? null);

            $templateCode = null;
            if (preg_match('/^(?:Template\s*:\s*)?([1-5][A-Z]{1,2}\*?(?:\s*\/\s*[1-5][A-Z]{1,2})?)(?:\s*\(([^)\n]{2,28})\))?(?=\s|[·•\-:|]|$)\s*[·•\-:|]?\s*/iu', $slotBody, $tcm)) {
                $baseCode = strtoupper(trim(preg_replace('/\s+/', ' ', $tcm[1]) ?? $tcm[1]));
                $parenDur = trim((string) ($tcm[2] ?? ''));
                $templateCode = ($parenDur !== '' && preg_match('/^\d+(?:\s*[-–]\s*\d+)?\s*s\b/i', $parenDur))
                    ? "{$baseCode} ({$parenDur})"
                    : $baseCode;
                $slotBody = trim(substr($slotBody, strlen($tcm[0])));
            } elseif (! empty($stackTokens[$slotNum - 1])) {
                $templateCode = strtoupper($stackTokens[$slotNum - 1]);
            }

            $rawEntries[] = [
                'slot_number' => $slotNum,
                'scheduled_time' => $scheduledTime,
                'template_code' => $templateCode,
                'body' => trim($slotBody),
            ];
        }

        // Pass 1 (Case A): Expand stacked/merged multi-slot cells where consecutive slot headers
        // (e.g. S4\nS5 or S3\nS4\nS5) have empty bodies followed by a single trailing combined body.
        $expanded = [];
        $entryCount = count($rawEntries);
        for ($idx = 0; $idx < $entryCount; $idx++) {
            $curr = $rawEntries[$idx];
            if ($curr['body'] !== '' || $idx + 1 >= $entryCount) {
                $expanded[] = $curr;
                continue;
            }

            $group = [$curr];
            $k = $idx + 1;
            while ($k < $entryCount && count($group) < 5) {
                $group[] = $rawEntries[$k];
                if ($rawEntries[$k]['body'] !== '') {
                    break;
                }
                $k++;
            }

            $last = $group[count($group) - 1];
            if (count($group) >= 2 && $last['body'] !== '') {
                $distributed = $this->distributeStackedSlotGroup($group, $stackTokens);
                foreach ($distributed as $item) {
                    $expanded[] = $item;
                }
                $idx = $k;
            } else {
                $expanded[] = $curr;
            }
        }

        // Pass 2 (Case B): Heal visual Y-line misalignment inside merged multi-slot PDF cells
        // (e.g. S3+S4+S5 sharing one table row where Col 3 wraps across Y lines, splitting S3 mid-parenthesis
        // onto S4's line and pushing S4+S5's Footage blocks onto S5's line).
        $expanded = $this->healMisalignedStackedSlotEntries($expanded, $stackTokens);

        $slotsByNumber = [];
        foreach ($expanded as $entry) {
            $slotNum = (int) $entry['slot_number'];
            if ($slotNum < 1 || $slotNum > 5 || isset($slotsByNumber[$slotNum])) {
                continue;
            }

            $slotBody = $this->stripSalonSlotPrefixBleed((string) $entry['body']);
            $parsedFields = $this->splitSalonSlotFieldsCleanly($slotBody, $dayDmKeyword);

            $slotsByNumber[$slotNum] = array_merge([
                'slot_number' => $slotNum,
                'scheduled_time' => $entry['scheduled_time'],
                'template_code' => $entry['template_code'] ?: (! empty($stackTokens[$slotNum - 1]) ? strtoupper($stackTokens[$slotNum - 1]) : null),
                'phase' => null,
            ], $parsedFields);
        }

        ksort($slotsByNumber);

        return array_values($slotsByNumber);
    }

    /**
     * Pair stacked slot headers (e.g. `S4 9:30 PM` + `S5 10:30 PM` or `S3` + `S4` + `S5`)
     * with their stacked template codes (`3A`, `4A`, `5A`) and content blocks inside a merged PDF cell.
     *
     * @param  list<array{slot_number: int, scheduled_time: ?string, template_code: ?string, body: string}>  $group
     * @param  list<string>  $stackTokens
     * @return list<array{slot_number: int, scheduled_time: ?string, template_code: ?string, body: string}>
     */
    protected function distributeStackedSlotGroup(array $group, array $stackTokens): array
    {
        $m = count($group);
        $combinedBody = trim($group[$m - 1]['body']);

        // 1. Collect any stacked template codes leading the combined body (e.g. "4A\n5A\n..." or "3A 4A 5A\n...")
        $foundCodesBySlot = [];
        foreach ($group as $g) {
            if (! empty($g['template_code']) && preg_match('/^([1-5])[A-D]$/', $g['template_code'], $gm)) {
                $foundCodesBySlot[(int) $gm[1]] = $g['template_code'];
            }
        }

        while (preg_match('/^([1-5][A-D])\b(?:\s*\([^)\n]{2,28}\))?\s*[·•\-:|]?\s*/u', $combinedBody, $cm)) {
            $code = strtoupper($cm[1]);
            $digit = (int) $code[0];
            // Only peel off if this code belongs to one of the stacked slots AND hasn't been seen with content yet
            $belongsToGroup = in_array($digit, array_column($group, 'slot_number'), true);
            if (! $belongsToGroup) {
                break;
            }
            $foundCodesBySlot[$digit] = $code;
            $combinedBody = trim(substr($combinedBody, strlen($cm[0])));
        }

        foreach ($group as &$g) {
            $sn = $g['slot_number'];
            if (isset($foundCodesBySlot[$sn])) {
                $g['template_code'] = $foundCodesBySlot[$sn];
            } elseif (! empty($stackTokens[$sn - 1])) {
                $g['template_code'] = strtoupper($stackTokens[$sn - 1]);
            }
        }
        unset($g);

        // 2. Priority A: Split combined body at inline/line-start template codes matching the stacked slots (e.g. "3A ... 4A ... 5A ...")
        $slotDigits = array_map(static fn (array $g): int => (int) $g['slot_number'], $group);
        $digitClass = implode('', array_unique($slotDigits));
        if (preg_match_all('/(?:^|\n|\s)([' . $digitClass . '][A-D])\b\s*[·•\-:|]?\s*/u', $combinedBody, $codeSplits, PREG_OFFSET_CAPTURE)
            && count($codeSplits[0]) >= $m - 1) {
            $chunksBySlot = [];
            $prefixChunk = trim(substr($combinedBody, 0, $codeSplits[0][0][1]));
            if ($prefixChunk !== '') {
                $chunksBySlot[$slotDigits[0]] = $prefixChunk;
            }
            $cCount = count($codeSplits[0]);
            for ($c = 0; $c < $cCount; $c++) {
                $code = strtoupper($codeSplits[1][$c][0]);
                $d = (int) $code[0];
                $foundCodesBySlot[$d] = $code;
                $sPos = $codeSplits[0][$c][1] + strlen($codeSplits[0][$c][0]);
                $ePos = ($c + 1 < $cCount) ? $codeSplits[0][$c + 1][1] : strlen($combinedBody);
                $chunksBySlot[$d] = trim(substr($combinedBody, $sPos, $ePos - $sPos));
            }
            if (count($chunksBySlot) >= $m) {
                foreach ($group as &$g) {
                    $sn = $g['slot_number'];
                    $g['template_code'] = $foundCodesBySlot[$sn] ?? $g['template_code'];
                    $g['body'] = $chunksBySlot[$sn] ?? '';
                }
                unset($g);

                return $group;
            }
        }

        // 3. Priority B: Split by coherent slot-start field markers (Footage:, Verified 5★, standalone Copy:/Offer:/Sticker:)
        $chunks = $this->splitCombinedBodyIntoSlotChunks($combinedBody, $m);

        for ($i = 0; $i < $m; $i++) {
            $group[$i]['body'] = $chunks[$i] ?? '';
        }

        return $group;
    }

    /**
     * Detect and heal visual Y-line misalignment across consecutive stacked slots (e.g. S3+S4+S5 in one merged cell)
     * without ever altering clean, properly aligned slot rows.
     *
     * @param  list<array{slot_number: int, scheduled_time: ?string, template_code: ?string, body: string}>  $entries
     * @param  list<string>  $stackTokens
     * @return list<array{slot_number: int, scheduled_time: ?string, template_code: ?string, body: string}>
     */
    protected function healMisalignedStackedSlotEntries(array $entries, array $stackTokens): array
    {
        $n = count($entries);
        if ($n < 2) {
            return $entries;
        }

        $result = [];
        $i = 0;

        while ($i < $n) {
            $groupEnd = $i;

            // Check if a misaligned multi-slot run begins at `$i`:
            //  - Case B1: `$entries[$i]` has an unclosed `(` or `"` continued on `$entries[$i + 1]`
            //  - Case B2: `$entries[$i + 1]` has leading wrapped continuation text before its own `Footage:`/`Visual:` block
            //             (e.g. `"4 slot.\nFootage: Day 4 evening poll card..."`)
            //  - Case B3: `$entries[$i + 1]` holds 2+ `Footage:`/`Visual:` blocks while `$entries[$i]` has none,
            //             or `$entries[$i]` holds 2+ blocks while `$entries[$i + 1]` is empty.
            $startsRun = false;
            if ($i + 1 < $n) {
                if ($this->hasUnclosedSyntaxSplit($entries[$i]['body'], $entries[$i + 1]['body'])
                    || $this->hasLeadingContinuationBeforeFootage($entries[$i + 1]['body'])) {
                    $startsRun = true;
                } elseif ($this->countSlotLeadMarkers($entries[$i + 1]['body']) >= 2
                    && $this->countSlotLeadMarkers($entries[$i]['body']) === 0) {
                    $startsRun = true;
                } elseif ($this->countSlotLeadMarkers($entries[$i]['body']) >= 2
                    && trim($entries[$i + 1]['body']) === '') {
                    $startsRun = true;
                }
            }

            if (! $startsRun) {
                $result[] = $entries[$i];
                $i++;
                continue;
            }

            $groupEnd = $i + 1;
            while ($groupEnd + 1 < $n) {
                $currBody = $entries[$groupEnd]['body'];
                $nextBody = $entries[$groupEnd + 1]['body'];

                if ($this->hasUnclosedSyntaxSplit($currBody, $nextBody)
                    || $this->hasLeadingContinuationBeforeFootage($nextBody)
                    || $this->countSlotLeadMarkers($nextBody) >= 2
                    || trim($nextBody) === '') {
                    $groupEnd++;
                    continue;
                }
                break;
            }

            $slice = array_slice($entries, $i, $groupEnd - $i + 1);
            $combined = trim(implode("\n", array_filter(
                array_map(static fn (array $e): string => trim($e['body']), $slice),
                static fn (string $b): bool => $b !== ''
            )));

            // Place the combined payload on the last element of `$slice` so `distributeStackedSlotGroup`
            // cleanly extracts template codes and splits coherent slot chunks across all slots in the run.
            $sliceCount = count($slice);
            for ($s = 0; $s < $sliceCount - 1; $s++) {
                $slice[$s]['body'] = '';
            }
            $slice[$sliceCount - 1]['body'] = $combined;

            foreach ($this->distributeStackedSlotGroup($slice, $stackTokens) as $healed) {
                $result[] = $healed;
            }

            $i = $groupEnd + 1;
        }

        return $result;
    }

    protected function hasUnclosedSyntaxSplit(string $prevBody, string $nextBody): bool
    {
        $prev = trim($prevBody);
        $next = trim($nextBody);
        if ($prev === '' || $next === '') {
            return false;
        }

        // Unclosed "(" in previous slot AND ")" appearing before any "(" in next slot
        $openParens = substr_count($prev, '(') - substr_count($prev, ')');
        if ($openParens > 0 && preg_match('/^[^(\n]*\)/', $next) === 1) {
            return true;
        }

        // Unclosed double quote in previous slot closed in next slot (without next slot starting a new Footage:/Copy: block)
        if ((substr_count($prev, '"') % 2) === 1
            && str_contains($next, '"')
            && preg_match('/^(?:Footage|Visual|Video|Copy|On-Screen|Verified\s*5|5★|Offer|Sticker)\s*:/iu', $next) !== 1) {
            return true;
        }

        // Trailing colon in previous slot (e.g. `Verified 5★ (Lahore - Ayesha K.):` or `Copy:`)
        // whose value wrapped onto the next slot's visual Y-line (without starting a new labeled field)
        if (str_ends_with($prev, ':')
            && preg_match('/^(?:Footage|Visual|Video|Copy|On-Screen|Verified\s*5|5★|Offer|Sticker)\s*:/iu', $next) !== 1) {
            return true;
        }

        return false;
    }

    protected function hasLeadingContinuationBeforeFootage(string $body): bool
    {
        $trimmed = trim($body);
        if ($trimmed === '') {
            return false;
        }

        if (! preg_match('/(?:^|\n|\s)(?:Footage|Visual)\s*:/iu', $trimmed, $m, PREG_OFFSET_CAPTURE)) {
            return false;
        }

        $prefix = trim(substr($trimmed, 0, $m[0][1]));
        if ($prefix === '') {
            return false;
        }

        // If the text before Footage: does not start its own labeled slot field, it is a wrapped tail from the previous slot
        return preg_match('/^(?:On-Screen\s*Copy|Copy|Verified\s*5|5★|Price\/Offer|Offer|Engagement\s+Sticker|Sticker)\s*:/iu', $prefix) !== 1;
    }

    protected function countSlotLeadMarkers(string $body): int
    {
        if (trim($body) === '') {
            return 0;
        }

        return (int) preg_match_all('/(?:^|\n|\s)(?:Footage|Visual)\s*:/iu', $body);
    }

    /**
     * Split a merged multi-slot cell body into `$count` individual slot payloads cleanly.
     *
     * @return list<string>
     */
    protected function splitCombinedBodyIntoSlotChunks(string $body, int $count): array
    {
        if ($count <= 1) {
            return [$body];
        }

        // Tokenize by major labeled sections while keeping each label attached to its segment
        $markerRx = '/(?=(?:^|\n|\s)(?:Footage|Visual|Verified\s*5\s*[★*☆]?(?:\s*Review)?(?:\s*\([^)\n]{1,70}\))?|5★\s*Review|On-Screen\s*Copy|Copy|Price\/Offer|Offer|Engagement\s+Sticker|Sticker)\s*:)/iu';
        $parts = array_values(array_filter(array_map('trim', preg_split($markerRx, $body) ?: []), static fn (string $p): bool => $p !== ''));

        if (count($parts) >= $count) {
            // Group complementary parts belonging to the SAME slot (e.g., Footage + Copy, Copy + Offer, Copy + Sticker)
            $slots = [];
            foreach ($parts as $part) {
                $isFootage = preg_match('/^(?:Footage|Visual)\s*:/i', $part) === 1;
                $isReview = preg_match('/^(?:Verified\s*5|5★)/i', $part) === 1;
                $isCopy = preg_match('/^(?:On-Screen\s*Copy|Copy)\s*:/i', $part) === 1;
                $isOffer = preg_match('/^(?:Price\/Offer|Offer)\s*:/i', $part) === 1;
                $isSticker = preg_match('/^(?:Engagement\s+Sticker|Sticker)\s*:/i', $part) === 1;

                if (empty($slots)) {
                    $slots[] = $part;
                    continue;
                }

                $lastIdx = count($slots) - 1;
                $last = $slots[$lastIdx];
                $lastHasCopy = preg_match('/\b(?:On-Screen\s*Copy|Copy)\s*:/i', $last) === 1;
                $lastHasFootage = preg_match('/\b(?:Footage|Visual)\s*:/i', $last) === 1;
                $lastHasReview = preg_match('/\b(?:Verified\s*5|5★)/i', $last) === 1;
                $lastHasOffer = preg_match('/\b(?:Price\/Offer|Offer)\s*:/i', $last) === 1;
                $lastHasSticker = preg_match('/\b(?:Engagement\s+Sticker|Sticker)\s*:/i', $last) === 1;

                // Attach Copy to a preceding Footage-only slot, Offer to a Copy/Footage slot, Sticker to a Copy/Footage slot
                if ($isCopy && $lastHasFootage && ! $lastHasCopy && ! $lastHasReview && ! $lastHasOffer && ! $lastHasSticker) {
                    $slots[$lastIdx] .= ' ' . $part;
                } elseif ($isOffer && ! $lastHasOffer && ! $lastHasSticker && ! $lastHasReview) {
                    $slots[$lastIdx] .= ' ' . $part;
                } elseif ($isSticker && ! $lastHasSticker && ! $lastHasOffer && ! $lastHasReview) {
                    $slots[$lastIdx] .= ' ' . $part;
                } elseif ($isReview && $lastHasFootage && ! $lastHasCopy && ! $lastHasReview) {
                    $slots[$lastIdx] .= ' ' . $part;
                } else {
                    $slots[] = $part;
                }
            }

            if (count($slots) >= $count) {
                $out = array_slice($slots, 0, $count - 1);
                $out[] = trim(implode(' ', array_slice($slots, $count - 1)));

                return $out;
            }
        }

        // Fallback: split non-empty lines evenly across the `$count` stacked slots
        $lines = array_values(array_filter(array_map('trim', explode("\n", $body)), static fn (string $l): bool => $l !== ''));
        if (count($lines) >= $count) {
            $per = (int) floor(count($lines) / $count);
            $out = [];
            for ($i = 0; $i < $count; $i++) {
                $slice = ($i === $count - 1)
                    ? array_slice($lines, $i * $per)
                    : array_slice($lines, $i * $per, $per);
                $out[] = trim(implode(' ', $slice));
            }

            return $out;
        }

        $out = array_fill(0, $count, '');
        $out[0] = $body;

        return $out;
    }

    /**
     * Strictly strip leaked slot/time/template tokens (`S3`, `· 6:30 PM 3A`, `6:30 PM`, `3A`, bullets)
     * from the start or middle of Salon story slot content.
     */
    protected function stripSalonSlotPrefixBleed(string $text): string
    {
        $clean = trim($text);

        // Strip repeated leading slot/time/template tokens (loop in case multiple leaked)
        for ($i = 0; $i < 3; $i++) {
            $before = $clean;
            $clean = preg_replace(
                '/^(?:[·•\-:|]\s*)?(?:S[1-5]\b\s*)?(?:[·•\-:|]\s*)?(?:\d{1,2}:\d{2}\s*(?:AM|PM)(?:\s*(?:QAT|AST|PKT))?\s*)?(?:[·•\-:|]\s*)?(?:[1-5][A-Z]\b\s*)?(?:[·•\-:|]\s*)+/iu',
                '',
                $clean
            ) ?? $clean;

            $clean = preg_replace(
                '/^(?:[·•]\s*)?\d{1,2}:\d{2}\s*(?:AM|PM)(?:\s+[1-5][A-Z])?\s*/iu',
                '',
                $clean
            ) ?? $clean;

            $clean = trim($clean, " \t\n\r·•|");
            if ($clean === $before) {
                break;
            }
        }

        // Remove mid-line leaked "· 6:30 PM 3A" artifacts caused by wrapped table rows
        $clean = preg_replace('/(?:^|\s)[·•]\s*\d{1,2}:\d{2}\s*(?:AM|PM)(?:\s+[1-5][A-Z])?\b\s*/iu', ' ', $clean) ?? $clean;

        return trim($clean);
    }

    /**
     * Clean, non-overlapping extraction of `footage_notes`, `on_screen_copy`, `review_or_proof`,
     * `sticker_or_cta`, and `dm_keyword` for a Salon story slot.
     *
     * Guarantees:
     *   - `footage_notes` stops cleanly before `Copy:` and before `Verified 5`
     *   - `on_screen_copy` excludes `Sticker:` and never duplicates `review_or_proof`
     *   - `review_or_proof` captures Verified 5★ reviews ONCE without bleeding into `footage_notes` or `on_screen_copy`
     *
     * @return array{footage_notes: ?string, on_screen_copy: ?string, review_or_proof: ?string, sticker_or_cta: ?string, dm_keyword: ?string}
     */
    protected function splitSalonSlotFieldsCleanly(string $slotBody, ?string $dayDmKeyword): array
    {
        $working = trim(preg_replace('/\s+/', ' ', $this->rejoinBrokenPdfTokens($slotBody)) ?? $slotBody);
        $working = $this->stripSalonSlotPrefixBleed($working);

        $slotDm = $dayDmKeyword;
        if (preg_match('/\bDM\s*[:"]?\s*([A-Z0-9_\-]{2,28})/i', $working, $sdm)) {
            $cand = strtoupper(trim($sdm[1]));
            if (! in_array($cand, ['US', 'TO', 'FOR', 'NOW', 'ME'], true)) {
                $slotDm = $cand;
            }
        }

        $footage = null;
        $onScreenCopy = null;
        $review = null;
        $sticker = null;

        $reviewLeadPattern = '(?:Verified\s*5(?:\s*[★*☆]|\s*-?\s*Star(?:\s+Buyer)?)?(?:\s*Review)?|Early\s+Tester|Verified\s+Buyer|Buyer\s+Proof|Verified\s+Tester|Customer\s+Review|Client\s+Review)(?:\s*\([^)]+\))?';

        // 1. Extract Engagement Sticker / Sticker (and remove from working text)
        $stopAfterSticker = '(?=\s+(?:Footage|Visual|Video|Copy|On-Screen\s*(?:Copy|Text)|' . $reviewLeadPattern . '|5★|5-Star)\s*:|$)';
        if (preg_match('/\b(?:Engagement\s+)?Sticker\s*:\s*(.+?)' . $stopAfterSticker . '/iu', $working, $m, PREG_OFFSET_CAPTURE)) {
            $sticker = $this->sanitizeSlotFieldValue($m[1][0]);
            $working = $this->removeSpan($working, $m[0][1], strlen($m[0][0]));
        }

        // 2. Extract Offer / Price/Offer if no Sticker yet (e.g. S4 "Offer: Only 8 slots left — DM HAIR")
        if ($sticker === null && preg_match('/\b(?:Price\/Offer|Offer\s*&\s*DM|Offer)\s*:\s*(.+?)' . $stopAfterSticker . '/iu', $working, $m, PREG_OFFSET_CAPTURE)) {
            $sticker = $this->sanitizeSlotFieldValue($m[1][0]);
            $working = $this->removeSpan($working, $m[0][1], strlen($m[0][0]));
        }

        // 3. Extract Verified 5★ / Early Tester / Verified Buyer / Buyer Proof reviews (Salon S3 AND Rituals S2)
        $stopAfterReview = '(?=\s+(?:Copy|On-Screen\s*(?:Copy|Text)|Footage|Visual|Engagement\s+Sticker|Sticker|Offer|Price\/Offer)\s*:|$)';
        if (preg_match('/\b(' . $reviewLeadPattern . '\s*:\s*.+?)' . $stopAfterReview . '/iu', $working, $m, PREG_OFFSET_CAPTURE)) {
            $review = $this->sanitizeSlotFieldValue($m[1][0]);
            $working = $this->removeSpan($working, $m[0][1], strlen($m[0][0]));
        } elseif (preg_match('/\b(?:5★|5-Star|5\*)\s*(?:Review|Buyer)\s*:\s*(.+?)' . $stopAfterReview . '/iu', $working, $m, PREG_OFFSET_CAPTURE)) {
            $review = $this->sanitizeSlotFieldValue($m[1][0]);
            $working = $this->removeSpan($working, $m[0][1], strlen($m[0][0]));
        } elseif (
            // Fallback: quoted testimonial attributed to a person/location right after Footage (when no explicit Copy: label exists)
            ! preg_match('/\b(?:On-Screen\s*(?:Copy|Text)|Copy|Text)\s*:/iu', $working)
            && preg_match('/\b([A-Z][A-Za-z.\s]{1,36}\([^)]{2,48}\)\s*:\s*"[^"]{12,}"[^"]*?)' . $stopAfterReview . '/u', $working, $m, PREG_OFFSET_CAPTURE)
        ) {
            $review = $this->sanitizeSlotFieldValue($m[1][0]);
            $working = $this->removeSpan($working, $m[0][1], strlen($m[0][0]));
        }

        // 4. Extract explicit Copy / On-Screen Copy (stopping cleanly before Footage/Sticker/Review)
        $stopAfterCopy = '(?=\s+(?:Footage|Visual|Video|Clip|B-Roll|Shot|' . $reviewLeadPattern . '|5★|5-Star|Engagement\s+Sticker|Sticker|Price\/Offer|Offer)\s*:|$)';
        if (preg_match('/\b(?:On-Screen\s*(?:Copy|Text)|Copy|Text)\s*:\s*(.+?)' . $stopAfterCopy . '/iu', $working, $m, PREG_OFFSET_CAPTURE)) {
            $onScreenCopy = $this->sanitizeSlotFieldValue($m[1][0]);
            $working = $this->removeSpan($working, $m[0][1], strlen($m[0][0]));
        }

        // 5. Extract explicit Footage / Visual (stopping cleanly before Copy or any Review attribution)
        $stopAfterFootage = '(?=\s+(?:On-Screen\s*(?:Copy|Text)|Copy|Text|' . $reviewLeadPattern . '|5★|5-Star|Engagement\s+Sticker|Sticker|Price\/Offer|Offer)\s*:|$)';
        if (preg_match('/\b(?:Footage|Visual|Video|Clip|B-Roll|Shot)\s*:\s*(.+?)' . $stopAfterFootage . '/iu', $working, $m, PREG_OFFSET_CAPTURE)) {
            $footage = $this->sanitizeSlotFieldValue($m[1][0]);
            $working = $this->removeSpan($working, $m[0][1], strlen($m[0][0]));
        }

        // 6. Assign any clean unlabelled remainder without EVER duplicating another field
        $remainder = $this->sanitizeSlotFieldValue($working);
        if ($remainder !== null) {
            if ($review !== null && $footage === null && ! $this->isDuplicateText($remainder, $review)) {
                $footage = $remainder;
            } elseif ($onScreenCopy === null && ! $this->isDuplicateText($remainder, $footage) && ! $this->isDuplicateText($remainder, $review)) {
                $onScreenCopy = $remainder;
            }
        }

        // 7. Final anti-duplication & anti-bleed guard across all fields
        if ($review !== null && $footage !== null) {
            if ($this->isDuplicateText($footage, $review)) {
                $footage = null;
            } elseif (mb_stripos($footage, $review) !== false) {
                $footage = $this->sanitizeSlotFieldValue(str_ireplace($review, '', $footage));
            }
        }

        if ($review !== null && $onScreenCopy !== null && $this->isDuplicateText($onScreenCopy, $review)) {
            $onScreenCopy = null;
        }

        if ($footage !== null && $onScreenCopy !== null && $this->isDuplicateText($footage, $onScreenCopy)) {
            $footage = null;
        }

        return [
            'footage_notes' => $footage,
            'on_screen_copy' => $onScreenCopy,
            'review_or_proof' => $review,
            'sticker_or_cta' => $sticker,
            'dm_keyword' => $slotDm,
        ];
    }

    protected function removeSpan(string $text, int $offset, int $length): string
    {
        $left = substr($text, 0, $offset);
        $right = substr($text, $offset + $length);

        return trim(preg_replace('/\s+/', ' ', $left . ' ' . $right) ?? '');
    }

    protected function sanitizeSlotFieldValue(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $clean = $this->stripSalonSlotPrefixBleed($raw);
        $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? $clean);
        $clean = trim($clean, " \t\n\r-|;·•");

        return $clean !== '' ? $clean : null;
    }

    protected function isDuplicateText(?string $a, ?string $b): bool
    {
        if ($a === null || $b === null) {
            return false;
        }
        $na = mb_strtolower(trim(preg_replace('/[^a-z0-9]+/iu', ' ', $a) ?? $a));
        $nb = mb_strtolower(trim(preg_replace('/[^a-z0-9]+/iu', ' ', $b) ?? $b));

        return $na !== '' && $nb !== '' && ($na === $nb || str_contains($na, $nb) && strlen($nb) >= 20 && strlen($na) <= strlen($nb) + 25);
    }

    // =========================================================================
    // FORMAT 3 (TEXT FALLBACK) — LALEEN RITUALS 30-DAY 4-STORY PLAN
    // =========================================================================

    /**
     * @return array<string, mixed>
     */
    protected function parseRitualsStoriesPlan(string $text, int $startYear): array
    {
        $defaults = ContentCalendarBrand::meta(ContentCalendarBrand::RITUALS)['default_slot_times'];
        $notes = [];
        $days = [];
        $seenDayNumbers = [];
        $duplicatesSkipped = 0;

        $phasePositions = [];
        if (preg_match_all('/(?:^|\n)\s*(Phase\s*[12]\s*[:\-]\s*[^\n]+)/i', $text, $pMatches, PREG_OFFSET_CAPTURE)) {
            foreach ($pMatches[1] as $pm) {
                $phasePositions[] = [
                    'offset' => $pm[1],
                    'label' => trim(preg_replace('/\s+/', ' ', $pm[0]) ?? $pm[0]),
                ];
            }
        }

        $dateFrag = '(?:\d{1,2}\s+(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*(?:\s+\d{4})?|(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*\s+\d{1,2}(?:,?\s+\d{4})?)';
        $pattern = '/(?:^|\n)\s*Day\s+(\d{1,2})\s*(?:\(\s*(' . $dateFrag . ')\s*\)|[-:|\s]\s*(' . $dateFrag . '))\s*(?:[-:|]\s*)?([^\n]*)/i';
        preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);

        $totalMatches = count($matches[0]);
        $prevDate = null;

        for ($i = 0; $i < $totalMatches; $i++) {
            $dayNum = (int) $matches[1][$i][0];
            $rawDate = trim((string) ($matches[2][$i][0] ?: $matches[3][$i][0]));
            $headerRest = trim((string) $matches[4][$i][0]);
            $matchOffset = $matches[0][$i][1];
            $blockStart = $matchOffset + strlen($matches[0][$i][0]);
            $blockEnd = ($i + 1 < $totalMatches) ? $matches[0][$i + 1][1] : strlen($text);
            $blockBody = trim(substr($text, $blockStart, $blockEnd - $blockStart));

            if (isset($seenDayNumbers[$dayNum])) {
                $duplicatesSkipped++;
                continue;
            }
            $seenDayNumbers[$dayNum] = true;

            $phase = null;
            foreach ($phasePositions as $pp) {
                if ($pp['offset'] <= $matchOffset) {
                    $phase = $pp['label'];
                }
            }
            if ($phase === null) {
                $phase = $dayNum <= 14
                    ? 'Phase 1: Pre-Launch Warm-Up & Waitlist'
                    : 'Phase 2: Official Launch & Sales Push';
            }

            $theme = trim($headerRest, " \t\n\r-:|");
            if ($theme === '' && preg_match('/^([^\n]+)(?=\n\s*(?:Story\s*[1-4]\b|S[1-4]\b))/i', $blockBody, $tm)) {
                $candidateTheme = trim($tm[1], " \t\n\r-:|");
                if (! preg_match('/^(?:Phase\s*[12]|Time|Slot|Template)/i', $candidateTheme)) {
                    $theme = $candidateTheme;
                }
            }

            $dmKeyword = null;
            if (preg_match('/DM\s*:\s*([A-Za-z0-9_\-]{2,28})/i', $headerRest . "\n" . $blockBody, $dm)) {
                $dmKeyword = strtoupper(trim($dm[1]));
            }

            $scheduledDate = $this->resolveDateWithRollover($rawDate, $startYear, $prevDate, $dayNum);
            $slots = $this->extractRitualsSlotsFromText($blockBody, $defaults, $phase);

            $days[] = [
                'day_number' => $dayNum,
                'scheduled_date' => $scheduledDate->toDateString(),
                'phase' => $phase,
                'theme' => $theme !== '' ? $theme : "Day {$dayNum} Stories",
                'stack_code' => null,
                'dm_keyword' => $dmKeyword,
                'slots' => $slots,
            ];
        }

        if ($duplicatesSkipped > 0) {
            $notes[] = 'Skipped ' . $duplicatesSkipped . ' duplicate day ' . ($duplicatesSkipped === 1 ? 'block' : 'blocks') . ' found later in PDF';
        }

        $itemsCount = array_sum(array_map(static fn (array $d): int => count($d['slots']), $days));
        [$rangeStart, $rangeEnd] = $this->computeDateRange($days);

        if (empty($days)) {
            $notes[] = 'No Laleen Rituals 4-Story day blocks (e.g. "Day 1 (28 Dec)") were detected in this PDF.';
        }

        return [
            'days' => $days,
            'reels' => [],
            'days_count' => count($days),
            'items_count' => $itemsCount,
            'duplicates_skipped' => $duplicatesSkipped,
            'date_range_start' => $rangeStart,
            'date_range_end' => $rangeEnd,
            'notes' => $notes,
        ];
    }

    /**
     * @param  array<int, string>  $defaultTimes
     * @return list<array<string, mixed>>
     */
    protected function extractRitualsSlotsFromText(string $blockBody, array $defaultTimes, ?string $phase): array
    {
        $slotPattern = '/(?:^|\n)\s*(?:S|Story\s*)([1-4])\b\s*(?:\(?\s*(\d{1,2}:\d{2}\s*(?:AM|PM)(?:\s*(?:PKT|AST|QAT))?)\s*\)?)?\s*[-:|]?\s*/i';
        preg_match_all($slotPattern, $blockBody, $slotMatches, PREG_OFFSET_CAPTURE);

        $slotsByNumber = [];
        $count = count($slotMatches[0]);

        for ($j = 0; $j < $count; $j++) {
            $slotNum = (int) $slotMatches[1][$j][0];
            if ($slotNum < 1 || $slotNum > 4 || isset($slotsByNumber[$slotNum])) {
                continue;
            }

            $rawTime = trim((string) $slotMatches[2][$j][0]);
            $startPos = $slotMatches[0][$j][1] + strlen($slotMatches[0][$j][0]);
            $endPos = ($j + 1 < $count) ? $slotMatches[0][$j + 1][1] : strlen($blockBody);
            $slotBody = trim(substr($blockBody, $startPos, $endPos - $startPos));

            if (preg_match('/\n\s*(?:Phase\s*[12]\s*[:\-]|Part\s*\d+\s*[:\-]|---\s*REPEATED)/i', $slotBody, $cut, PREG_OFFSET_CAPTURE)) {
                $slotBody = trim(substr($slotBody, 0, $cut[0][1]));
            }

            $timeToUse = $rawTime !== ''
                ? strtoupper(trim(preg_replace('/\s+/', ' ', $rawTime) ?? $rawTime))
                : ($defaultTimes[$slotNum] ?? '11:00 AM');

            $slotsByNumber[$slotNum] = $this->parseRitualsStoryCell($slotBody, $slotNum, $timeToUse, $phase);
        }

        ksort($slotsByNumber);

        return array_values($slotsByNumber);
    }

    // =========================================================================
    // FORMAT 2 & FORMAT 4 — REELS POSTING PLAN (COORDINATE TABLE + PART 4 COVERS)
    // =========================================================================

    /**
     * Coordinate-aware multi-column parser for `Part 2: Finalized Reel Calendar`
     * (both 5-column `Day & Date | Pillar & Service | 0-3s Hook | Core Concept, Asset & Caption | DM CTA`
     * and 6-column layouts) and `4. Locked Cover Schedule` / `Part 4: Locked Cover Schedule`.
     *
     * @param  list<list<array{x: float, y: float, text: string}>>  $pagesTokens
     * @return array<string, mixed>|null
     */
    protected function parseReelsFromCoordinates(
        array $pagesTokens,
        string $brand,
        int $startYear,
        string $streamText = ''
    ): ?array {
        // Flatten pages into visual lines while tracking whether we crossed into Section/Part 4 (Locked Cover Schedule)
        $mainPageLines = [];
        $coverPageLines = [];
        $inCoverSection = false;

        foreach ($pagesTokens as $pageTokens) {
            $lines = $this->groupTokensIntoLines($pageTokens, 3.8);
            $mainLines = [];
            $coverLines = [];

            foreach ($lines as $line) {
                if (! $inCoverSection && $this->isCoverScheduleHeading($line['text'])) {
                    $inCoverSection = true;
                }

                if ($inCoverSection) {
                    $coverLines[] = $line;
                } else {
                    $mainLines[] = $line;
                }
            }

            if (! empty($mainLines)) {
                $mainPageLines[] = $mainLines;
            }
            if (! empty($coverLines)) {
                $coverPageLines[] = $coverLines;
            }
        }

        // Try multi-column coordinate table extraction on Part 2 (Finalized Reel Calendar)
        $reels = $this->extractReelsRowsFromCoordinateLines($mainPageLines, $brand, $startYear);

        // If no multi-column table header existed (e.g., linear preformatted Reel PDF), return null so text parser runs
        if ($reels === null) {
            return null;
        }

        $notes = [];
        $coversAttached = 0;

        if (! empty($reels)) {
            $coversByDay = [];

            if (! empty($coverPageLines)) {
                $coversByDay = $this->extractCoverScheduleFromCoordinateLines($coverPageLines, $reels);

                // Fallback to text-based cover parser if Part 4 wasn't a multi-column header table
                if (empty($coversByDay)) {
                    $coverText = implode("\n", array_map(
                        static fn (array $pageL): string => implode("\n", array_map(static fn (array $l): string => $l['text'], $pageL)),
                        $coverPageLines
                    ));
                    $coversByDay = $this->parseCoverScheduleSection($coverText, $reels);
                }
            }

            // Secondary cover fallback from raw PDF stream text if coordinate pass missed cover rows
            if (empty($coversByDay) && $streamText !== '') {
                $streamCover = $this->extractCoverSectionFromText($streamText);
                if ($streamCover !== '') {
                    $coversByDay = $this->parseCoverScheduleSection($streamCover, $reels);
                }
            }

            $coversAttached = $this->attachCoversToReels($reels, $coversByDay);
        }

        if ($coversAttached > 0) {
            $notes[] = "Attached locked cover schedule to {$coversAttached} " . ($coversAttached === 1 ? 'reel' : 'reels');
        }

        [$rangeStart, $rangeEnd] = $this->computeDateRange($reels);

        return [
            'days' => [],
            'reels' => $reels,
            'days_count' => count($reels),
            'items_count' => count($reels),
            'duplicates_skipped' => 0,
            'date_range_start' => $rangeStart,
            'date_range_end' => $rangeEnd,
            'notes' => $notes,
        ];
    }

    /**
     * Detect `4. Locked Cover Schedule`, `Part 4: Locked Cover Schedule`, `IG Cover Lockup Schedule`, etc.
     * Avoids false matches on numbered bullets like `"4. Film in 60fps"`.
     */
    protected function isCoverScheduleHeading(string $line): bool
    {
        return preg_match(
            '/^\s*(?:(?:Part\s*4|Section\s*4|4\s*[.:\-)]|Part\s*3\.4|Section\s*3\.4|3\.4\s*[.:\-)]?)\s*[^\n]{0,45}Cover\s*(?:Schedule|Lockup|Plan)|Part\s*(?:4|3\.4)\b\s*[:\-—]|Locked\s+Cover\s+Schedule|IG\s+Cover\s+Lockup\s+Schedule)/iu',
            $line
        ) === 1;
    }

    /**
     * Detect post-calendar numbered sections (Part 3 / 3. Editorial Moodboard / Execution Checklist / Part 5)
     * so non-calendar prose never bleeds into the final Reel row.
     */
    protected function isReelPostTableSectionHeading(string $line): bool
    {
        return preg_match(
            '/^\s*(?:Part\s*[35]\b|Section\s*[35]\b|[35]\s*[.:\-)]\s*(?:Editorial|Moodboard|Execution|Filming|Production|Creative|Visual|Posting|Checklist|Brand|Style|Guidelines|Notes|Summary|Cover))/iu',
            $line
        ) === 1;
    }

    /**
     * Extract Cover Schedule section substring from plain text if present.
     */
    protected function extractCoverSectionFromText(string $text): string
    {
        if (preg_match(
            '/(?:^|\n)\s*(?:(?:Part\s*4|Section\s*4|4\s*[.:\-)]|Part\s*3\.4|Section\s*3\.4|3\.4\s*[.:\-)]?)\s*[^\n]{0,45}Cover\s*(?:Schedule|Lockup|Plan)[^\n]*|Part\s*(?:4|3\.4)\b\s*[:\-—][^\n]*|Locked\s+Cover\s+Schedule[^\n]*|IG\s+Cover\s+Lockup\s+Schedule[^\n]*)/iu',
            $text,
            $m,
            PREG_OFFSET_CAPTURE
        )) {
            return trim(substr($text, $m[0][1]));
        }

        return '';
    }

    /**
     * Attach parsed Cover Schedule entries onto matching Reels by day_number (or scheduled_date fallback).
     *
     * @param  list<array<string, mixed>>  $reels
     * @param  array<int, array{cover_image_notes: ?string, cover_lockup_category: ?string, cover_lockup_title: ?string, day_of_month?: ?int, month_num?: ?int}>  $coversByDay
     */
    protected function attachCoversToReels(array &$reels, array $coversByDay): int
    {
        $attached = 0;

        foreach ($reels as &$reel) {
            $dNum = (int) $reel['day_number'];
            $matched = $coversByDay[$dNum] ?? null;

            if ($matched === null && ! empty($reel['scheduled_date']) && preg_match('/^\d{4}-(\d{2})-(\d{2})$/', (string) $reel['scheduled_date'], $dm)) {
                $rMonth = (int) $dm[1];
                $rDay = (int) $dm[2];
                foreach ($coversByDay as $cand) {
                    if (($cand['day_of_month'] ?? null) === $rDay && ($cand['month_num'] ?? null) === $rMonth) {
                        $matched = $cand;
                        break;
                    }
                }
            }

            if ($matched !== null) {
                $reel['cover_image_notes'] = $matched['cover_image_notes'] ?? null;
                $reel['cover_lockup_category'] = $matched['cover_lockup_category'] ?? null;
                $reel['cover_lockup_title'] = $matched['cover_lockup_title'] ?? null;
                $attached++;
            }
        }
        unset($reel);

        return $attached;
    }

    /**
     * @param  list<list<array{y: float, tokens: list<array{x: float, y: float, text: string}>, text: string}>>  $pageLinesList
     * @return list<array<string, mixed>>|null
     */
    protected function extractReelsRowsFromCoordinateLines(array $pageLinesList, string $brand, int $startYear): ?array
    {
        $activeCols = null; // ['roles' => list<string>, 'bounds' => list<float>]
        $rawRows = [];
        $currentRow = null;

        foreach ($pageLinesList as $lines) {
            $lineCount = count($lines);
            $headerIdx = null;
            $skipIdx = [];

            for ($i = 0; $i < $lineCount; $i++) {
                // Support 1-line, 2-line, and 3-line wrapped table headers (e.g. "Day &\nDate" | "Core Concept,\nAsset &\nCaption")
                $detected = $this->detectReelsHeaderColumns($lines[$i]['tokens']);
                $headerEndIdx = $i;

                if ($detected === null && $i + 1 < $lineCount && abs($lines[$i]['y'] - $lines[$i + 1]['y']) <= 22.0) {
                    $detected = $this->detectReelsHeaderColumns(array_merge($lines[$i]['tokens'], $lines[$i + 1]['tokens']));
                    if ($detected !== null) {
                        $headerEndIdx = $i + 1;
                    }
                }

                if ($detected === null && $i + 2 < $lineCount && abs($lines[$i]['y'] - $lines[$i + 2]['y']) <= 34.0) {
                    $detected = $this->detectReelsHeaderColumns(array_merge(
                        $lines[$i]['tokens'],
                        $lines[$i + 1]['tokens'],
                        $lines[$i + 2]['tokens']
                    ));
                    if ($detected !== null) {
                        $headerEndIdx = $i + 2;
                    }
                }

                // If 1-line matched, skip up to 2 immediately following wrapped header continuation lines
                // (e.g. "Date", "Service", "Asset & Caption", "CTA") rather than letting them spill before D1
                if ($detected !== null) {
                    $contChecks = 0;
                    while ($contChecks < 2 && $headerEndIdx + 1 < $lineCount
                        && abs($lines[$headerEndIdx]['y'] - $lines[$headerEndIdx + 1]['y']) <= 16.0) {
                        $nextLineText = trim($lines[$headerEndIdx + 1]['text']);
                        if (preg_match('/^\s*(?:D|Day\s*)\d{1,2}\b/i', $nextLineText)
                            || preg_match('/(?:^|\s)(?:V|T|Asset|Caption)\s*:/i', $nextLineText)) {
                            break;
                        }
                        if (preg_match('/^(?:Date|Service|Topic|Hook|Core|Concept|Asset|Caption|Hashtags|CTA|DM|Branch|&|,)+(?:\s+(?:Date|Service|Topic|Hook|Core|Concept|Asset|Caption|Hashtags|CTA|DM|Branch|&|,)+)*$/i', $nextLineText)) {
                            $headerEndIdx++;
                            $contChecks++;
                            continue;
                        }
                        break;
                    }
                }

                if ($detected !== null) {
                    $headerIdx = $i;
                    for ($h = $i; $h <= $headerEndIdx; $h++) {
                        $skipIdx[$h] = true;
                    }

                    $bodyTokens = [];
                    for ($k = $headerEndIdx + 1; $k < $lineCount; $k++) {
                        if (isset($skipIdx[$k])) {
                            continue;
                        }
                        foreach ($lines[$k]['tokens'] as $bt) {
                            $bodyTokens[] = $bt;
                        }
                    }

                    $activeCols = [
                        'roles' => $detected['roles'],
                        'bounds' => $this->computeColumnBoundaries($detected['xs'], $bodyTokens),
                    ];
                    break;
                }
            }

            if ($activeCols === null) {
                continue;
            }

            $colCount = count($activeCols['roles']);

            for ($i = 0; $i < $lineCount; $i++) {
                if (isset($skipIdx[$i])) {
                    continue;
                }
                if ($headerIdx !== null && $i < $headerIdx) {
                    continue;
                }

                $line = $lines[$i];
                $fullText = trim($line['text']);
                if ($fullText === '') {
                    continue;
                }

                // Stop collecting Part 2 table rows when Part 3 / 3. Editorial Moodboard / Part 5 begins
                if ($this->isReelPostTableSectionHeading($fullText)) {
                    if ($currentRow !== null) {
                        $rawRows[] = $currentRow;
                        $currentRow = null;
                    }
                    $activeCols = null;
                    break;
                }

                // Skip repeated table headers on continuation pages
                if ($this->detectReelsHeaderColumns($line['tokens']) !== null) {
                    continue;
                }

                $colTokens = array_fill(0, $colCount, []);
                foreach ($line['tokens'] as $tok) {
                    $cIdx = $this->resolveColumnIndex($tok['x'], $activeCols['bounds']);
                    $colTokens[$cIdx][] = $tok;
                }

                $colTexts = [];
                for ($c = 0; $c < $colCount; $c++) {
                    $colTexts[$c] = $this->joinLineTokens($colTokens[$c]);
                }

                // New Reel row starts whenever column 0 (`Day & Date`) begins with `D1`..`D30` or `Day 1`..`Day 30`
                if (preg_match('/^\s*(?:D|Day\s*)(\d{1,2})\b/i', $colTexts[0], $dm)) {
                    if ($currentRow !== null) {
                        $rawRows[] = $currentRow;
                    }
                    $currentRow = [
                        'day_number' => (int) $dm[1],
                        'roles' => $activeCols['roles'],
                        'cols' => array_fill(0, $colCount, []),
                    ];
                }

                if ($currentRow !== null) {
                    for ($c = 0; $c < $colCount; $c++) {
                        if ($colTexts[$c] !== '') {
                            $currentRow['cols'][$c][] = $colTexts[$c];
                        }
                    }
                }
            }
        }

        if ($currentRow !== null) {
            $rawRows[] = $currentRow;
        }

        if (empty($rawRows)) {
            return null;
        }

        $reels = [];
        $seenDays = [];
        $prevDate = null;

        foreach ($rawRows as $row) {
            $dayNum = (int) $row['day_number'];
            if ($dayNum < 1 || $dayNum > 31 || isset($seenDays[$dayNum])) {
                continue;
            }
            $seenDays[$dayNum] = true;

            $byRole = [];
            foreach ($row['roles'] as $idx => $roleKey) {
                $rawCell = implode("\n", $row['cols'][$idx] ?? []);
                $byRole[$roleKey] = trim($this->rejoinBrokenPdfTokens($rawCell));
            }

            // Reconstruct date across multi-line stacked cells like "D1\nFri, 25\nDec" -> "D1 Fri, 25 Dec"
            $dayDateText = trim(preg_replace('/\s+/', ' ', ($byRole['day_date'] ?? '') . ' ' . ($byRole['date'] ?? '')) ?? '');
            $rawDate = $this->extractDateFragmentFromText($dayDateText);
            $scheduledDate = $this->resolveDateWithRollover($rawDate, $startYear, $prevDate, $dayNum);

            // Pillar & Service/Topic
            $pillar = null;
            $serviceOrTopic = null;
            if (! empty($byRole['pillar']) && ! empty($byRole['service'])) {
                $pillar = trim(preg_replace('/\s+/', ' ', $byRole['pillar']) ?? '');
                $serviceOrTopic = trim(preg_replace('/\s+/', ' ', $byRole['service']) ?? '');
            } elseif (! empty($byRole['pillar_service'])) {
                $psLines = array_values(array_filter(array_map('trim', explode("\n", $byRole['pillar_service']))));
                if (count($psLines) >= 2 && ! str_contains($psLines[0], '|') && ! str_contains($psLines[0], ':')) {
                    // Handle 2-line pillar headers like "Approved\nGiveaway", "Problem-Solving &\nEducation", "Luxury Aesthetic &\nASMR"
                    $isTwoLinePillar = count($psLines) >= 3 && (
                        preg_match('/^(?:Approved|UGC\s*&\s*Social|Problem-Solving\s*&|Luxury\s+Aesthetic\s*&|Transformations\s*&|Social|Community\s*&)$/i', $psLines[0]) === 1
                        || preg_match('/[&\/]$/', $psLines[0]) === 1
                        || preg_match('/^(?:Giveaway|Proof|Education|ASMR|Awareness|Conversion)$/i', $psLines[1]) === 1
                    );
                    if ($isTwoLinePillar) {
                        $pillar = trim($psLines[0] . ' ' . $psLines[1]);
                        $serviceOrTopic = trim(implode(' ', array_slice($psLines, 2)));
                    } else {
                        $pillar = $psLines[0];
                        $serviceOrTopic = trim(implode(' ', array_slice($psLines, 1)));
                    }
                } else {
                    $flatPs = trim(preg_replace('/\s+/', ' ', $byRole['pillar_service']) ?? '');
                    [$pillar, $serviceOrTopic] = $this->splitPillarAndTopic($flatPs, $byRole['pillar_service'], $dayNum);
                }
            }

            // Hook (V: / T:) + Core Concept, Asset & Caption (supports BOTH 5-col combined and 6-col split layouts)
            $hookCol = $byRole['hook'] ?? '';
            $conceptAssetCol = $byRole['concept_asset'] ?? '';
            $captionCol = $byRole['caption'] ?? '';
            $hookAndConcept = trim($hookCol . "\n" . $conceptAssetCol);

            $hookVisual = $this->extractLabeledField($hookAndConcept, ['V', 'Visual Hook', '0-3s Visual', 'Visual']);
            $hookText = $this->extractLabeledField($hookAndConcept, ['T', 'Text Hook', 'On-Screen Text', '0-3s Text', 'Hook Text']);

            // Fallback if hook column omitted V:/T: labels
            if ($hookVisual === null && $hookText === null && $hookCol !== '') {
                $hookText = trim(preg_replace('/\s+/', ' ', $hookCol) ?? '');
            }

            $assetRaw = $this->extractLabeledField($hookAndConcept, ['Asset', 'File', 'Video File', 'Clip']);
            if ($assetRaw === null && preg_match('/([A-Za-z0-9][A-Za-z0-9_-]*\.(?:mp4|mov|m4v))/i', $hookAndConcept, $am)) {
                $assetRaw = $am[1];
            }
            $assetFilename = $this->cleanAssetFilename($assetRaw);

            $branchScope = ! empty($byRole['branch'])
                ? trim(preg_replace('/\s+/', ' ', $byRole['branch']) ?? '')
                : ($this->extractLabeledField($hookAndConcept . "\n" . $captionCol, ['Branch', 'Branches', 'Location', 'Scope'])
                    ?? $this->detectBranchScopeInBlock($hookAndConcept . "\n" . $captionCol, $brand));

            // Caption & Hashtags: check dedicated Caption column first, then combined `Core Concept, Asset & Caption` column
            $captionSource = $captionCol !== '' ? $captionCol : $conceptAssetCol;
            $captionRaw = $this->extractLabeledField($captionSource, ['Caption']);
            if ($captionRaw === null && $hookAndConcept !== $captionSource) {
                $captionRaw = $this->extractLabeledField($hookAndConcept, ['Caption']);
            }
            if ($captionRaw === null && $captionCol !== '') {
                $captionRaw = trim(preg_replace('/\s+/', ' ', $captionCol) ?? '');
            } elseif ($captionRaw === null && $conceptAssetCol !== '') {
                // In 5-col layout without an explicit "Caption:" prefix, use the remaining concept/caption prose
                // after removing Asset: and Branch: lines
                $fallbackCaption = preg_replace('/(?:^|\n)\s*(?:Asset|File|Video File|Branch|Branches)\s*:\s*[^\n]+/i', '', $conceptAssetCol) ?? $conceptAssetCol;
                $fallbackCaption = trim(preg_replace('/\s+/', ' ', $fallbackCaption) ?? '');
                if ($fallbackCaption !== '') {
                    $captionRaw = $fallbackCaption;
                }
            }

            $hashtags = null;
            $hashtagSource = $captionRaw ?? $captionSource;
            if ($hashtagSource !== '' && preg_match_all('/#[A-Za-z0-9_]+/', $hashtagSource, $hm) && ! empty($hm[0])) {
                $hashtags = implode(' ', array_values(array_unique($hm[0])));
                if ($captionRaw !== null) {
                    $withoutTags = trim((string) preg_replace('/(?:\s*#[A-Za-z0-9_]+)+$/', '', $captionRaw));
                    if ($withoutTags !== '') {
                        $captionRaw = $withoutTags;
                    }
                }
            }

            // DM CTA (with wrapped uppercase token repair e.g. GIVEAW\nAY -> GIVEAWAY)
            $dmCtaRaw = $byRole['dm_cta'] ?? $this->extractLabeledField($captionSource . "\n" . $hookCol, ['DM CTA', 'CTA', 'Call to Action']);
            $dmCta = $this->cleanDmCta($dmCtaRaw);

            $reels[] = [
                'day_number' => $dayNum,
                'scheduled_date' => $scheduledDate->toDateString(),
                'pillar' => $pillar,
                'service_or_topic' => $serviceOrTopic ?: "Day {$dayNum} Reel",
                'hook_visual' => $hookVisual,
                'hook_text' => $hookText,
                'asset_filename' => $assetFilename,
                'branch_scope' => $branchScope,
                'caption' => $captionRaw !== '' ? $captionRaw : null,
                'hashtags' => $hashtags,
                'dm_cta' => $dmCta,
                'cover_image_notes' => null,
                'cover_lockup_category' => null,
                'cover_lockup_title' => null,
            ];
        }

        return ! empty($reels) ? $reels : null;
    }

    /**
     * Anchor-based detection of 5-column (`Day & Date | Pillar & Service | 0-3s Hook | Core Concept, Asset & Caption | DM CTA`)
     * and 6-column Reel table headers. Immune to narrow portrait column gaps and 2–3 line wrapped header cells.
     *
     * @param  list<array{x: float, y: float, text: string}>  $tokens
     * @return array{roles: list<string>, xs: list<float>}|null
     */
    protected function detectReelsHeaderColumns(array $tokens): ?array
    {
        if (empty($tokens)) {
            return null;
        }

        // Reject data rows that accidentally contain words like "Asset:" or "Caption:" or "DM"
        $joinedAll = $this->joinLineTokens($tokens);
        if (preg_match('/(?:^|\s)(?:V|T|Asset|Caption)\s*:/i', $joinedAll) || preg_match('/\.mp4\b/i', $joinedAll)) {
            return null;
        }

        $sorted = $tokens;
        usort($sorted, static function (array $a, array $b): int {
            if (abs($a['x'] - $b['x']) > 1.5) {
                return $a['x'] <=> $b['x'];
            }

            return $b['y'] <=> $a['y'];
        });

        $anchors = []; // role => leftmost X
        $count = count($sorted);

        for ($i = 0; $i < $count; $i++) {
            $t = trim($sorted[$i]['text']);
            if ($t === '') {
                continue;
            }
            $x = $sorted[$i]['x'];
            $nextSameLine = '';
            for ($j = $i + 1; $j < $count; $j++) {
                if (abs($sorted[$j]['y'] - $sorted[$i]['y']) <= 5.0) {
                    $nextSameLine = trim($sorted[$j]['text']);
                    break;
                }
            }
            $pair = trim($t . ' ' . $nextSameLine);

            // Column 1: Day & Date / Day / Date / Day / D#
            if (! isset($anchors['day_date']) && preg_match('/^(?:Day(?:\s*[&\/]\s*Date)?|Day\s*&|D#)\b/i', $t)) {
                $anchors['day_date'] = $x;
                continue;
            }

            // Separate Date column ONLY if not part of "Day & Date" / "Day / Date"
            if (! isset($anchors['date']) && preg_match('/^Date\b/i', $t)) {
                $nearDay = isset($anchors['day_date']) && abs($x - $anchors['day_date']) <= 35.0;
                $precededByAmp = $i > 0 && preg_match('/[&\/]$/', trim($sorted[$i - 1]['text'])) === 1 && abs($sorted[$i - 1]['y'] - $sorted[$i]['y']) <= 5.0;
                if (! $nearDay && ! $precededByAmp) {
                    $anchors['date'] = $x;
                }
                continue;
            }

            // Column 2: Pillar & Service (or Pillar / Topic)
            if (! isset($anchors['pillar']) && preg_match('/^Pillar\b/i', $t)) {
                $anchors['pillar'] = $x;
                continue;
            }
            if (! isset($anchors['service']) && preg_match('/^(?:Service|Topic)\b/i', $t)) {
                $nearPillar = isset($anchors['pillar']) && abs($x - $anchors['pillar']) <= 45.0;
                $precededByAmp = $i > 0 && preg_match('/[&\/]$/', trim($sorted[$i - 1]['text'])) === 1 && abs($sorted[$i - 1]['y'] - $sorted[$i]['y']) <= 5.0;
                if (! $nearPillar && ! $precededByAmp) {
                    $anchors['service'] = $x;
                }
                continue;
            }

            // Column 3: 0-3s Hook / Hook
            if (! isset($anchors['hook']) && (preg_match('/^(?:0\s*[-–]\s*3\s*s|Hook)\b/i', $t) || preg_match('/^0\s*[-–]\s*3\s*s\s+Hook\b/i', $pair))) {
                $anchors['hook'] = $x;
                continue;
            }

            // Column 4: Core Concept, Asset & Caption / Core Concept, Asset / Asset
            if (! isset($anchors['concept_asset']) && preg_match('/^(?:Core\s+Concept|Core\b|Concept\b|Asset\b)/i', $t)) {
                $anchors['concept_asset'] = $x;
                continue;
            }

            // Optional separate Branch column
            if (! isset($anchors['branch']) && preg_match('/^(?:Branch|Branches|Location)\b/i', $t)) {
                $anchors['branch'] = $x;
                continue;
            }

            // Optional separate Caption column (ONLY when NOT part of "Core Concept, Asset & Caption")
            if (! isset($anchors['caption']) && preg_match('/^(?:Caption|Hashtags)\b/i', $t)) {
                $isCombinedCaption = false;
                if (isset($anchors['concept_asset'])) {
                    // Check if same line contains "Core Concept" / "Asset &" right before this Caption token,
                    // OR if wrapped directly underneath Core Concept within ~45pt X
                    if (abs($x - $anchors['concept_asset']) <= 45.0) {
                        $isCombinedCaption = true;
                    } elseif (preg_match('/(?:Core\s+Concept|Asset)\s*[,&]\s*(?:Asset\s*&\s*)?Caption/i', $joinedAll)) {
                        $isCombinedCaption = true;
                    }
                }
                if (! $isCombinedCaption) {
                    $anchors['caption'] = $x;
                }
                continue;
            }

            // Column 5 (or 6): DM CTA / CTA
            if (! isset($anchors['dm_cta']) && (preg_match('/^(?:DM\s+CTA|DM\b|CTA\b)/i', $t) || preg_match('/^DM\s+CTA\b/i', $pair))) {
                $anchors['dm_cta'] = $x;
                continue;
            }
        }

        // Normalize pillar/service into pillar_service when they share one column
        if (isset($anchors['pillar']) && ! isset($anchors['service'])) {
            $anchors['pillar_service'] = $anchors['pillar'];
            unset($anchors['pillar']);
        } elseif (! isset($anchors['pillar']) && isset($anchors['service'])) {
            $anchors['pillar_service'] = $anchors['service'];
            unset($anchors['service']);
        }

        // If header has Pillar + Hook + Concept/Asset or DM CTA, infer Day & Date on far left if missed
        if (! isset($anchors['day_date']) && isset($anchors['hook']) && (isset($anchors['pillar_service']) || isset($anchors['pillar']))) {
            $firstKnownX = min($anchors);
            $leftmostTokX = $sorted[0]['x'];
            if ($leftmostTokX < $firstKnownX - 15.0) {
                $anchors['day_date'] = $leftmostTokX;
            }
        }

        if (count($anchors) < 3 || ! isset($anchors['day_date'])) {
            return null;
        }

        // Require at least two non-day Reel columns (e.g. Pillar, Hook, Concept/Asset, Caption, DM CTA)
        $reelColsPresent = 0;
        foreach (['pillar_service', 'pillar', 'service', 'hook', 'concept_asset', 'caption', 'dm_cta'] as $rc) {
            if (isset($anchors[$rc])) {
                $reelColsPresent++;
            }
        }
        if ($reelColsPresent < 2) {
            return null;
        }

        asort($anchors);
        $roles = array_keys($anchors);
        $xs = array_values($anchors);

        // Guard against two columns resolving to practically identical X (< 8pt apart)
        $cleanRoles = [];
        $cleanXs = [];
        foreach ($roles as $idx => $rKey) {
            $rx = (float) $xs[$idx];
            if (! empty($cleanXs) && ($rx - $cleanXs[count($cleanXs) - 1]) < 8.0) {
                continue;
            }
            $cleanRoles[] = $rKey;
            $cleanXs[] = $rx;
        }

        if (count($cleanRoles) < 3) {
            return null;
        }

        return [
            'roles' => $cleanRoles,
            'xs' => $cleanXs,
        ];
    }

    /**
     * Extract a calendar date fragment (e.g. "25 Dec", "Fri, 25 Dec", "Dec 25, 2026") from text,
     * including after joining multi-line "D1\nFri, 25\nDec" -> "D1 Fri, 25 Dec".
     */
    protected function extractDateFragmentFromText(string $text): string
    {
        $flat = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
        $monthAlt = '(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*';
        $dateFrag = '(?:\d{1,2}\s+' . $monthAlt . '(?:\s+\d{4})?|' . $monthAlt . '\s+\d{1,2}(?:,?\s+\d{4})?)';

        if (preg_match('/\b(' . $dateFrag . ')\b/i', $flat, $m)) {
            return trim($m[1]);
        }

        return '';
    }

    /**
     * Coordinate-aware extractor for `4. Locked Cover Schedule` / `Part 4: Locked Cover Schedule`.
     *
     * @param  list<list<array{y: float, tokens: list<array{x: float, y: float, text: string}>, text: string}>>  $coverPageLines
     * @param  list<array<string, mixed>>  $reels
     * @return array<int, array{cover_image_notes: ?string, cover_lockup_category: ?string, cover_lockup_title: ?string, day_of_month: ?int, month_num: ?int}>
     */
    protected function extractCoverScheduleFromCoordinateLines(array $coverPageLines, array $reels): array
    {
        $reelDateMap = $this->buildReelDayDateMap($reels);
        $activeCols = null;
        $rawRows = [];
        $currentRow = null;

        foreach ($coverPageLines as $lines) {
            $lineCount = count($lines);
            $headerIdx = null;
            $skipIdx = [];

            for ($i = 0; $i < $lineCount; $i++) {
                $detected = $this->detectCoverHeaderColumns($lines[$i]['tokens']);
                $headerEndIdx = $i;

                if ($detected === null && $i + 1 < $lineCount && abs($lines[$i]['y'] - $lines[$i + 1]['y']) <= 22.0) {
                    $detected = $this->detectCoverHeaderColumns(array_merge($lines[$i]['tokens'], $lines[$i + 1]['tokens']));
                    if ($detected !== null) {
                        $headerEndIdx = $i + 1;
                    }
                }

                if ($detected !== null) {
                    $headerIdx = $i;
                    for ($h = $i; $h <= $headerEndIdx; $h++) {
                        $skipIdx[$h] = true;
                    }

                    $bodyTokens = [];
                    for ($k = $headerEndIdx + 1; $k < $lineCount; $k++) {
                        if (isset($skipIdx[$k])) {
                            continue;
                        }
                        foreach ($lines[$k]['tokens'] as $bt) {
                            $bodyTokens[] = $bt;
                        }
                    }

                    $activeCols = [
                        'roles' => $detected['roles'],
                        'bounds' => $this->computeColumnBoundaries($detected['xs'], $bodyTokens),
                    ];
                    break;
                }
            }

            if ($activeCols === null) {
                continue;
            }

            $colCount = count($activeCols['roles']);
            for ($i = 0; $i < $lineCount; $i++) {
                if (isset($skipIdx[$i]) || ($headerIdx !== null && $i < $headerIdx)) {
                    continue;
                }
                $line = $lines[$i];
                if ($this->detectCoverHeaderColumns($line['tokens']) !== null) {
                    continue;
                }

                $colTokens = array_fill(0, $colCount, []);
                foreach ($line['tokens'] as $tok) {
                    $cIdx = $this->resolveColumnIndex($tok['x'], $activeCols['bounds']);
                    $colTokens[$cIdx][] = $tok;
                }
                $colTexts = [];
                for ($c = 0; $c < $colCount; $c++) {
                    $colTexts[$c] = $this->joinLineTokens($colTokens[$c]);
                }

                $dayInfo = $this->extractCoverDayInfoFromPrefix($colTexts[0], $reelDateMap);
                if ($dayInfo !== null) {
                    if ($currentRow !== null) {
                        $rawRows[] = $currentRow;
                    }
                    $currentRow = [
                        'day_number' => $dayInfo['day_number'],
                        'day_of_month' => $dayInfo['day_of_month'],
                        'month_num' => $dayInfo['month_num'],
                        'roles' => $activeCols['roles'],
                        'cols' => array_fill(0, $colCount, []),
                    ];
                }

                if ($currentRow !== null) {
                    for ($c = 0; $c < $colCount; $c++) {
                        if ($colTexts[$c] !== '') {
                            $currentRow['cols'][$c][] = $colTexts[$c];
                        }
                    }
                }
            }
        }

        if ($currentRow !== null) {
            $rawRows[] = $currentRow;
        }

        $covers = [];
        foreach ($rawRows as $row) {
            $dayNum = (int) $row['day_number'];
            if ($dayNum < 1 || $dayNum > 31 || isset($covers[$dayNum])) {
                continue;
            }

            $byRole = [];
            foreach ($row['roles'] as $idx => $roleKey) {
                $byRole[$roleKey] = trim($this->rejoinBrokenPdfTokens(implode("\n", $row['cols'][$idx] ?? [])));
            }

            $coverNotes = isset($byRole['cover_image']) && $byRole['cover_image'] !== ''
                ? trim(preg_replace('/\s+/', ' ', $byRole['cover_image']) ?? '')
                : null;

            [$cat, $title] = $this->splitLockup($byRole['cover_lockup'] ?? '');

            $covers[$dayNum] = [
                'cover_image_notes' => $coverNotes,
                'cover_lockup_category' => $cat,
                'cover_lockup_title' => $title,
                'day_of_month' => $row['day_of_month'] ?? null,
                'month_num' => $row['month_num'] ?? null,
            ];
        }

        return $covers;
    }

    /**
     * Anchor-based Cover Schedule table header detector (supports `Day & Date`, `Day / Date`, `Day`, `Date`,
     * `Recommended Cover Image`, `Final IG Cover Lockup` across 1 or 2 wrapped header lines).
     *
     * @param  list<array{x: float, y: float, text: string}>  $tokens
     * @return array{roles: list<string>, xs: list<float>}|null
     */
    protected function detectCoverHeaderColumns(array $tokens): ?array
    {
        if (empty($tokens)) {
            return null;
        }

        $sorted = $tokens;
        usort($sorted, static function (array $a, array $b): int {
            if (abs($a['x'] - $b['x']) > 1.5) {
                return $a['x'] <=> $b['x'];
            }

            return $b['y'] <=> $a['y'];
        });

        $anchors = [];
        $count = count($sorted);

        for ($i = 0; $i < $count; $i++) {
            $t = trim($sorted[$i]['text']);
            if ($t === '') {
                continue;
            }
            $x = $sorted[$i]['x'];
            $nextSameLine = '';
            for ($j = $i + 1; $j < $count; $j++) {
                if (abs($sorted[$j]['y'] - $sorted[$i]['y']) <= 5.0) {
                    $nextSameLine = trim($sorted[$j]['text']);
                    break;
                }
            }
            $pair = trim($t . ' ' . $nextSameLine);

            if (! isset($anchors['day_date']) && preg_match('/^(?:Day(?:\s*[&\/]\s*Date)?|Day\s*&|D#)\b/i', $t)) {
                $anchors['day_date'] = $x;
                continue;
            }
            if (! isset($anchors['reel']) && preg_match('/^Reel\b/i', $t)) {
                if (isset($anchors['day_date']) && ($x - $anchors['day_date']) >= 18.0) {
                    $anchors['reel'] = $x;
                } elseif (! isset($anchors['day_date'])) {
                    $anchors['day_date'] = $x;
                }
                continue;
            }
            if (! isset($anchors['date']) && preg_match('/^Date\b/i', $t)) {
                $nearDay = isset($anchors['day_date']) && abs($x - $anchors['day_date']) <= 35.0;
                $precededByAmp = $i > 0 && preg_match('/[&\/]$/', trim($sorted[$i - 1]['text'])) === 1 && abs($sorted[$i - 1]['y'] - $sorted[$i]['y']) <= 5.0;
                if (! $nearDay && ! $precededByAmp) {
                    $anchors['date'] = $x;
                }
                continue;
            }
            if (! isset($anchors['cover_image']) && (preg_match('/^(?:Recommended|Cover\s+Image|Cover\s+Frame|Thumbnail|Visual\s+Frame)/i', $t) || preg_match('/^Recommended\s+Cover/i', $pair))) {
                $anchors['cover_image'] = $x;
                continue;
            }
            if (! isset($anchors['cover_lockup']) && (preg_match('/^(?:Final\s+IG|IG\s+Cover|Cover\s+Lockup|Lockup|Text\s+Lockup)/i', $t) || preg_match('/^(?:Final\s+IG|IG\s+Cover|Cover\s+Lockup)/i', $pair))) {
                $anchors['cover_lockup'] = $x;
                continue;
            }
        }

        if (! isset($anchors['cover_lockup']) && ! isset($anchors['cover_image'])) {
            return null;
        }
        if (count($anchors) < 3) {
            return null;
        }

        asort($anchors);

        return [
            'roles' => array_keys($anchors),
            'xs' => array_values($anchors),
        ];
    }

    /**
     * Text-based Reels parser (handles linear text, wrapped 3-line date cells `D1\nFri, 25\nDec`,
     * interleaved multi-column text fallback, rejoined `.mp4` filenames, rejoined `GIVEAWAY`,
     * and space-missing `D125 Dec` / `D327 Dec` / `D428 Dec` covers).
     *
     * @return array<string, mixed>
     */
    protected function parseReelsPlan(string $text, string $brand, int $startYear): array
    {
        $text = $this->rejoinBrokenPdfTokens($text);
        $notes = [];
        $reels = [];
        $seenDayNumbers = [];
        $duplicatesSkipped = 0;

        $mainText = $text;
        $coverSectionText = '';
        if (preg_match(
            '/(?:^|\n)\s*(?:(?:Part\s*4|Section\s*4|4\s*[.:\-)]|Part\s*3\.4|Section\s*3\.4|3\.4\s*[.:\-)]?)\s*[^\n]{0,45}Cover\s*(?:Schedule|Lockup|Plan)[^\n]*|Part\s*(?:4|3\.4)\b\s*[:\-—][^\n]*|Locked\s+Cover\s+Schedule[^\n]*|IG\s+Cover\s+Lockup\s+Schedule[^\n]*)/iu',
            $text,
            $partMatch,
            PREG_OFFSET_CAPTURE
        )) {
            $splitPos = $partMatch[0][1];
            $mainText = trim(substr($text, 0, $splitPos));
            $coverSectionText = trim(substr($text, $splitPos));
        }

        // Trim any post-calendar Part 3 / 3. Editorial Moodboard block from mainText
        if (preg_match('/(?:^|\n)\s*(?:Part\s*3\b|Section\s*3\b|3\s*[.:\-)]\s*(?:Editorial|Moodboard|Execution|Filming|Production|Creative|Visual|Posting|Checklist))/iu', $mainText, $p3Match, PREG_OFFSET_CAPTURE)) {
            $beforeP3 = trim(substr($mainText, 0, $p3Match[0][1]));
            if ($beforeP3 !== '') {
                $mainText = $beforeP3;
            }
        }

        // Pass 1: Direct inline or consecutive multi-line "D1\nFri, 25\nDec" / "D1 Fri, 25 Dec" / "Day 1 (25 Dec)"
        $weekdayOpt = '(?:(?:Mon|Tue|Tues|Wed|Thu|Thur|Thurs|Fri|Sat|Sun)[a-z]*,?\s+)?';
        $monthAlt = '(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*';
        $dateFrag = '(?:\d{1,2}\s+' . $monthAlt . '(?:\s+\d{4})?|' . $monthAlt . '\s+\d{1,2}(?:,?\s+\d{4})?)';
        $reelPattern = '/(?:^|\n)\s*(?:D|Day\s*)(\d{1,2})\b\s*[-:|(\s]*(' . $weekdayOpt . $dateFrag . ')\)?\s*[-:|]?\s*([^\n]*)/is';
        preg_match_all($reelPattern, $mainText, $matches, PREG_OFFSET_CAPTURE);

        $blocks = [];
        $totalMatches = count($matches[0]);
        for ($i = 0; $i < $totalMatches; $i++) {
            $dayNum = (int) $matches[1][$i][0];
            $rawDate = trim(preg_replace('/\s+/', ' ', (string) $matches[2][$i][0]) ?? '');
            $firstLineRest = trim((string) $matches[3][$i][0]);
            $blockStart = $matches[0][$i][1] + strlen($matches[0][$i][0]);
            $blockEnd = ($i + 1 < $totalMatches) ? $matches[0][$i + 1][1] : strlen($mainText);
            $blockBody = trim(substr($mainText, $blockStart, $blockEnd - $blockStart));

            $blocks[] = [
                'day_number' => $dayNum,
                'raw_date' => $rawDate,
                'first_line_rest' => $firstLineRest,
                'block_body' => $blockBody,
            ];
        }

        // Pass 2: Interleaved multi-column fallback where "D1", "Fri, 25", and "Dec" appear at the start of
        // stacked visual lines separated by other columns' text
        if (empty($blocks)) {
            preg_match_all('/(?:^|\n)\s*(?:D|Day\s*)(\d{1,2})\b[ \t]*([^\n]*)/i', $mainText, $anchorMatches, PREG_OFFSET_CAPTURE);
            $aCount = count($anchorMatches[0]);
            for ($i = 0; $i < $aCount; $i++) {
                $dayNum = (int) $anchorMatches[1][$i][0];
                if ($dayNum < 1 || $dayNum > 31) {
                    continue;
                }
                $firstLineRest = trim((string) $anchorMatches[2][$i][0]);
                $blockStart = $anchorMatches[0][$i][1] + strlen($anchorMatches[0][$i][0]);
                $blockEnd = ($i + 1 < $aCount) ? $anchorMatches[0][$i + 1][1] : strlen($mainText);
                $blockBody = trim(substr($mainText, $blockStart, $blockEnd - $blockStart));

                // Reconstruct date when "Fri, 25" is on line 2 and "Dec" is on line 3 (interleaved layout) FIRST
                $rawDate = '';
                $dayOfMonth = null;
                $monthToken = null;
                $bodyLines = array_slice(explode("\n", $blockBody), 0, 5);
                foreach ($bodyLines as $bl) {
                    $t = trim($bl);
                    if ($dayOfMonth === null && preg_match('/^(?:Mon|Tue|Tues|Wed|Thu|Thur|Thurs|Fri|Sat|Sun)[a-z]*,?\s+(\d{1,2})\b/i', $t, $wdm)) {
                        $dayOfMonth = (int) $wdm[1];
                    }
                    if ($monthToken === null && preg_match('/^(' . $monthAlt . ')\b/i', $t, $mm)) {
                        $monthToken = $mm[1];
                    }
                }
                if ($dayOfMonth !== null && $monthToken !== null) {
                    $rawDate = "{$dayOfMonth} {$monthToken}";
                } else {
                    $rawDate = $this->extractDateFragmentFromText($firstLineRest . "\n" . implode("\n", $bodyLines));
                }

                // Only accept blocks that carry actual Reel signals (date, hook, asset, or caption)
                if ($rawDate === '' && ! preg_match('/(?:\bV:\s*|\bAsset:\s*|\.mp4\b|\bCaption:\s*)/i', $firstLineRest . "\n" . $blockBody)) {
                    continue;
                }

                $blocks[] = [
                    'day_number' => $dayNum,
                    'raw_date' => $rawDate,
                    'first_line_rest' => $firstLineRest,
                    'block_body' => $blockBody,
                ];
            }
        }

        $prevDate = null;

        foreach ($blocks as $blk) {
            $dayNum = (int) $blk['day_number'];
            if ($dayNum < 1 || $dayNum > 31) {
                continue;
            }
            if (isset($seenDayNumbers[$dayNum])) {
                $duplicatesSkipped++;
                continue;
            }
            $seenDayNumbers[$dayNum] = true;

            $rawDate = $blk['raw_date'];
            $firstLineRest = $blk['first_line_rest'];
            $blockBody = $blk['block_body'];

            // Stop at Part 3 / 5 dividers
            if (preg_match('/\n\s*(?:Part\s*[35]\b|Section\s*[35]\b|[35]\s*[.:\-)]\s*(?:Editorial|Moodboard|Execution|Filming|Production|Creative|Checklist))/iu', $blockBody, $cut, PREG_OFFSET_CAPTURE)) {
                $blockBody = trim(substr($blockBody, 0, $cut[0][1]));
            }

            $scheduledDate = $this->resolveDateWithRollover($rawDate, $startYear, $prevDate, $dayNum);
            $fullBlock = trim($firstLineRest . "\n" . $blockBody);

            $hookVisual = $this->extractLabeledField($fullBlock, ['V', 'Visual Hook', '0-3s Visual', 'Visual']);
            $hookText = $this->extractLabeledField($fullBlock, ['T', 'Text Hook', 'On-Screen Text', '0-3s Text', 'Hook Text']);
            $assetRaw = $this->extractLabeledField($fullBlock, ['Asset', 'File', 'Video File', 'Clip']);
            if ($assetRaw === null && preg_match('/([A-Za-z0-9][A-Za-z0-9_-]*\.(?:mp4|mov|m4v))/i', $fullBlock, $am)) {
                $assetRaw = $am[1];
            }
            $assetFilename = $this->cleanAssetFilename($assetRaw);

            $dmCtaRaw = $this->extractLabeledField($fullBlock, ['DM CTA', 'CTA', 'Call to Action']);
            $dmCta = $this->cleanDmCta($dmCtaRaw);
            $captionRaw = $this->extractLabeledField($fullBlock, ['Caption']);
            $branchScope = $this->extractLabeledField($fullBlock, ['Branch', 'Branches', 'Location', 'Scope']);

            if ($branchScope === null) {
                $branchScope = $this->detectBranchScopeInBlock($fullBlock, $brand);
            }

            $hashtags = null;
            if (preg_match_all('/#[A-Za-z0-9_]+/', $captionRaw ?? $fullBlock, $hashMatches) && ! empty($hashMatches[0])) {
                $uniqueTags = array_values(array_unique($hashMatches[0]));
                $hashtags = implode(' ', $uniqueTags);
                if ($captionRaw !== null) {
                    $captionWithoutTags = trim((string) preg_replace('/(?:\s*#[A-Za-z0-9_]+)+$/', '', $captionRaw));
                    if ($captionWithoutTags !== '') {
                        $captionRaw = $captionWithoutTags;
                    }
                }
            }

            $headerPart = $firstLineRest;
            if ($headerPart === '' && preg_match('/^([^\n]+)/', $blockBody, $hm)) {
                $headerPart = trim($hm[1]);
            }
            $headerPart = trim((string) preg_replace('/\b(?:V|T|Asset|Caption|DM CTA|Branch|Core Concept)\s*:.*$/is', '', $headerPart));
            [$pillar, $serviceOrTopic] = $this->splitPillarAndTopic($headerPart, $fullBlock, $dayNum);

            $reels[] = [
                'day_number' => $dayNum,
                'scheduled_date' => $scheduledDate->toDateString(),
                'pillar' => $pillar,
                'service_or_topic' => $serviceOrTopic,
                'hook_visual' => $hookVisual,
                'hook_text' => $hookText,
                'asset_filename' => $assetFilename,
                'branch_scope' => $branchScope,
                'caption' => $captionRaw,
                'hashtags' => $hashtags,
                'dm_cta' => $dmCta,
                'cover_image_notes' => null,
                'cover_lockup_category' => null,
                'cover_lockup_title' => null,
            ];
        }

        $coversAttached = 0;
        if ($coverSectionText !== '' && ! empty($reels)) {
            $coversByDay = $this->parseCoverScheduleSection($coverSectionText, $reels);
            $coversAttached = $this->attachCoversToReels($reels, $coversByDay);
        }

        if ($coversAttached > 0) {
            $notes[] = "Attached locked cover schedule to {$coversAttached} " . ($coversAttached === 1 ? 'reel' : 'reels');
        }
        if ($duplicatesSkipped > 0) {
            $notes[] = 'Skipped ' . $duplicatesSkipped . ' duplicate day ' . ($duplicatesSkipped === 1 ? 'block' : 'blocks') . ' found later in PDF';
        }
        if (empty($reels)) {
            $notes[] = 'No Reel rows (e.g. "D1 Fri, 25 Dec" or "Day 1 (25 Dec)") were detected in this PDF.';
        }

        [$rangeStart, $rangeEnd] = $this->computeDateRange($reels);

        return [
            'days' => [],
            'reels' => $reels,
            'days_count' => count($reels),
            'items_count' => count($reels),
            'duplicates_skipped' => $duplicatesSkipped,
            'date_range_start' => $rangeStart,
            'date_range_end' => $rangeEnd,
            'notes' => $notes,
        ];
    }

    /**
     * Build `[day_number => ['day' => dayOfMonth, 'month' => monthNum]]` from parsed Reels
     * to deterministically disambiguate space-missing cover codes like `D125 Dec`, `D327 Dec`, `D428 Dec`.
     *
     * @param  list<array<string, mixed>>  $reels
     * @return array<int, array{day: int, month: int}>
     */
    protected function buildReelDayDateMap(array $reels): array
    {
        $map = [];
        foreach ($reels as $reel) {
            $dNum = (int) ($reel['day_number'] ?? 0);
            $dateStr = (string) ($reel['scheduled_date'] ?? '');
            if ($dNum > 0 && preg_match('/^\d{4}-(\d{2})-(\d{2})$/', $dateStr, $m)) {
                $map[$dNum] = ['month' => (int) $m[1], 'day' => (int) $m[2]];
            }
        }

        return $map;
    }

    /**
     * Extract `day_number` (plus calendar `day_of_month` & `month_num` when present) from a cover-row prefix,
     * handling BOTH spaced (`D2 26 Dec`, `D1`, `Day 1 25 Dec`) and space-missing concatenated PDF tokens
     * (`D125 Dec`, `D327 Dec`, `D428 Dec`).
     *
     * @param  array<int, array{day: int, month: int}>  $reelDateMap
     * @return array{day_number: int, day_of_month: ?int, month_num: ?int}|null
     */
    protected function extractCoverDayInfoFromPrefix(string $prefix, array $reelDateMap): ?array
    {
        $clean = trim($prefix);
        if ($clean === '') {
            return null;
        }

        $monthAlt = '(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*';

        // Case 1: Space-missing concatenation like "D125 Dec", "D327 Dec", "D428 Dec", "D1215 Jan"
        if (preg_match('/^D(\d{2,4})\s*' . $monthAlt . '\b/i', $clean, $m)) {
            $digits = $m[1];
            $monthNum = self::MONTH_MAP[strtolower($m[2])] ?? 0;
            $resolved = $this->disambiguateConcatenatedDayDateWithCalendar($digits, $monthNum, $reelDateMap);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        // Case 2: Spaced "D2 26 Dec", "Day 1 25 Dec", "D1 (25 Dec)"
        if (preg_match('/^(?:D|Day\s*)(\d{1,2})\b\s*[-:|(\s]*(\d{1,2})\s+' . $monthAlt . '\b/i', $clean, $m2)) {
            return [
                'day_number' => (int) $m2[1],
                'day_of_month' => (int) $m2[2],
                'month_num' => self::MONTH_MAP[strtolower($m2[3])] ?? null,
            ];
        }

        // Case 3: Day index only on line 1 ("D1", "Day 1")
        if (preg_match('/^(?:D|Day\s*)(\d{1,2})\b/i', $clean, $m3)) {
            return [
                'day_number' => (int) $m3[1],
                'day_of_month' => null,
                'month_num' => null,
            ];
        }

        return null;
    }

    /**
     * Split concatenated digits from e.g. `D125 Dec` (`"125"`, Dec) -> `['day_number' => 1, 'day_of_month' => 25, 'month_num' => 12]`.
     *
     * @param  array<int, array{day: int, month: int}>  $reelDateMap
     * @return array{day_number: int, day_of_month: ?int, month_num: ?int}|null
     */
    protected function disambiguateConcatenatedDayDateWithCalendar(string $digits, int $monthNum, array $reelDateMap): ?array
    {
        $len = strlen($digits);
        $candidates = [];

        for ($split = 1; $split <= min(2, $len - 1); $split++) {
            $dayNum = (int) substr($digits, 0, $split);
            $dateDay = (int) substr($digits, $split);
            if ($dayNum >= 1 && $dayNum <= 31 && $dateDay >= 1 && $dateDay <= 31) {
                $exactMatch = isset($reelDateMap[$dayNum])
                    && $reelDateMap[$dayNum]['day'] === $dateDay
                    && ($monthNum === 0 || $reelDateMap[$dayNum]['month'] === $monthNum);

                $candidates[] = [
                    'day_number' => $dayNum,
                    'day_of_month' => $dateDay,
                    'month_num' => $monthNum > 0 ? $monthNum : null,
                    'exact' => $exactMatch,
                    'in_reels' => isset($reelDateMap[$dayNum]),
                ];
            }
        }

        foreach ($candidates as $c) {
            if ($c['exact']) {
                return ['day_number' => $c['day_number'], 'day_of_month' => $c['day_of_month'], 'month_num' => $c['month_num']];
            }
        }
        foreach ($candidates as $c) {
            if ($c['in_reels']) {
                return ['day_number' => $c['day_number'], 'day_of_month' => $c['day_of_month'], 'month_num' => $c['month_num']];
            }
        }
        if (! empty($candidates)) {
            $first = $candidates[0];

            return ['day_number' => $first['day_number'], 'day_of_month' => $first['day_of_month'], 'month_num' => $first['month_num']];
        }

        $asDay = (int) $digits;
        if ($asDay >= 1 && $asDay <= 31) {
            return ['day_number' => $asDay, 'day_of_month' => null, 'month_num' => $monthNum > 0 ? $monthNum : null];
        }

        return null;
    }

    /**
     * Parse `4. Locked Cover Schedule` / `Part 4: Locked Cover Schedule` rows
     * (tolerates `D2 26 Dec`, space-missing `D125 Dec`, `D327 Dec`, `D428 Dec`, and multi-line rows).
     *
     * @param  list<array<string, mixed>>  $reels
     * @return array<int, array{cover_image_notes: ?string, cover_lockup_category: ?string, cover_lockup_title: ?string, day_of_month: ?int, month_num: ?int}>
     */
    protected function parseCoverScheduleSection(string $coverSectionText, array $reels = []): array
    {
        $reelDateMap = $this->buildReelDayDateMap($reels);
        $covers = [];

        $monthAlt = '(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*';
        // Matches BOTH:
        //   - Space-missing "D125 Dec ...", "D327 Dec ...", "D428 Dec ..."
        //   - Spaced "D2 26 Dec ...", "Day 1 (25 Dec) ...", "D1\n25 Dec ..."
        $pattern = '/(?:^|\n)\s*(?:D(\d{2,4})\s*(' . $monthAlt . ')\b|(?:D|Day\s*)(\d{1,2})\b\s*[-:|(\s]*(?:(\d{1,2})\s+(' . $monthAlt . ')|(' . $monthAlt . ')\s+(\d{1,2}))?\)?)\s*[-:|]?\s*([^\n]*)/i';
        preg_match_all($pattern, $coverSectionText, $matches, PREG_OFFSET_CAPTURE);

        $count = count($matches[0]);
        for ($i = 0; $i < $count; $i++) {
            $concatDigits = trim((string) ($matches[1][$i][0] ?? ''));
            $concatMonth = trim((string) ($matches[2][$i][0] ?? ''));
            $normalDay = trim((string) ($matches[3][$i][0] ?? ''));
            $dayOfMonth = null;
            $monthNum = null;

            if ($concatDigits !== '') {
                $mNum = self::MONTH_MAP[strtolower($concatMonth)] ?? 0;
                $resolved = $this->disambiguateConcatenatedDayDateWithCalendar($concatDigits, $mNum, $reelDateMap);
                $dayNum = $resolved['day_number'] ?? null;
                $dayOfMonth = $resolved['day_of_month'] ?? null;
                $monthNum = $resolved['month_num'] ?? null;
            } else {
                $dayNum = (int) $normalDay;
                if (($matches[4][$i][0] ?? '') !== '' && ($matches[5][$i][0] ?? '') !== '') {
                    $dayOfMonth = (int) $matches[4][$i][0];
                    $monthNum = self::MONTH_MAP[strtolower($matches[5][$i][0])] ?? null;
                } elseif (($matches[6][$i][0] ?? '') !== '' && ($matches[7][$i][0] ?? '') !== '') {
                    $monthNum = self::MONTH_MAP[strtolower($matches[6][$i][0])] ?? null;
                    $dayOfMonth = (int) $matches[7][$i][0];
                }
            }

            if ($dayNum === null || $dayNum < 1 || $dayNum > 31 || isset($covers[$dayNum])) {
                continue;
            }

            $firstLine = trim((string) $matches[8][$i][0]);
            $startPos = $matches[0][$i][1] + strlen($matches[0][$i][0]);
            $endPos = ($i + 1 < $count) ? $matches[0][$i + 1][1] : strlen($coverSectionText);
            $rest = trim(substr($coverSectionText, $startPos, $endPos - $startPos));
            $rawBlock = trim($firstLine . "\n" . $rest);
            $chunk = trim(preg_replace('/\s+/', ' ', $firstLine . ' ' . $rest) ?? '');

            $coverNotes = null;
            $lockupCategory = null;
            $lockupTitle = null;

            $labeledImg = $this->extractLabeledField($rawBlock, ['Recommended Cover Image', 'Cover Image', 'Cover']);
            $labeledLockup = $this->extractLabeledField($rawBlock, ['Final IG Cover Lockup', 'IG Cover Lockup', 'Cover Lockup', 'Lockup']);

            if ($labeledLockup !== null) {
                [$lockupCategory, $lockupTitle] = $this->splitLockup($labeledLockup);
                $coverNotes = $labeledImg;
            } elseif (preg_match('/\b([A-Z][A-Z0-9 &+\-]{2,26})\s*[\/|]\s*([^|\n]{2,90})$/', $chunk, $lm)) {
                $lockupCategory = trim($lm[1]);
                $lockupTitle = trim($lm[2]);
                $before = trim(substr($chunk, 0, strlen($chunk) - strlen($lm[0])), " \t\n\r-:|");
                $coverNotes = $before !== '' ? $before : $labeledImg;
            } elseif (preg_match('/(?:^|\n)\s*([A-Z][A-Z0-9 &+\-]{2,26})\s*\n\s*([^\n]{2,90})\s*$/', $rawBlock, $lm2)) {
                $lockupCategory = trim($lm2[1]);
                $lockupTitle = trim($lm2[2]);
                $before = trim(substr($rawBlock, 0, strlen($rawBlock) - strlen($lm2[0])), " \t\n\r-:|");
                $coverNotes = $before !== '' ? trim(preg_replace('/\s+/', ' ', $before) ?? '') : $labeledImg;
            } else {
                $coverNotes = $labeledImg ?? ($chunk !== '' ? $chunk : null);
            }

            $covers[$dayNum] = [
                'cover_image_notes' => $coverNotes,
                'cover_lockup_category' => $lockupCategory,
                'cover_lockup_title' => $lockupTitle,
                'day_of_month' => $dayOfMonth,
                'month_num' => $monthNum,
            ];
        }

        return $covers;
    }

    /**
     * Split a cover lockup string supporting:
     *   - "TRANSFORMATION / Caramel Lob"
     *   - "TRANSFORMATION | Caramel Lob"
     *   - Multi-line "TRANSFORMATION\nCaramel Lob"
     *
     * @return array{0: ?string, 1: ?string}
     */
    protected function splitLockup(string $raw): array
    {
        $clean = trim($raw);
        if ($clean === '') {
            return [null, null];
        }

        // Handle slash or pipe separator on single or wrapped text
        $flat = trim(preg_replace('/\s+/', ' ', $clean) ?? $clean);
        if (preg_match('/^([^\/|]+?)\s*[\/|]\s*(.+)$/', $flat, $m)) {
            return [trim($m[1]), trim($m[2])];
        }

        // Handle ALL-CAPS category separated by " - " or ": " (e.g. "EDUCATION - Self-Care", "GIVEAWAY: Win 500 QAR")
        if (preg_match('/^([A-Z][A-Z0-9 &+]{2,26})\s*(?::|\s-\s)\s*(.+)$/', $flat, $mDash)) {
            return [trim($mDash[1]), trim($mDash[2])];
        }

        // Handle two-line lockup: Line 1 = ALL CAPS category, Line 2+ = Title
        $lines = array_values(array_filter(array_map('trim', explode("\n", $clean))));
        if (count($lines) >= 2 && preg_match('/^[A-Z0-9 &+\-]{3,28}$/', $lines[0])) {
            return [$lines[0], trim(implode(' ', array_slice($lines, 1)))];
        }

        return [null, $flat];
    }

    /**
     * @return array{0: ?string, 1: string}
     */
    protected function splitPillarAndTopic(string $headerLine, string $fullBlock, int $dayNum): array
    {
        $explicitPillar = $this->extractLabeledField($fullBlock, ['Pillar', 'Content Pillar']);
        $explicitService = $this->extractLabeledField($fullBlock, ['Service', 'Topic', 'Offer']);

        if ($explicitPillar !== null || $explicitService !== null) {
            return [
                $explicitPillar,
                $explicitService ?: ($headerLine !== '' ? $headerLine : "Day {$dayNum} Reel"),
            ];
        }

        $clean = trim($headerLine, " \t\n\r-:|");
        if ($clean === '') {
            return [null, "Day {$dayNum} Reel"];
        }

        if (preg_match('/^\[([^\]]+)\]\s*(.+)$/', $clean, $bm)) {
            return [trim($bm[1]), trim($bm[2])];
        }
        if (preg_match('/^([A-Za-z &\/+]{3,34}?)\s*(?:\||-|:)\s*(.+)$/', $clean, $sm)) {
            return [trim($sm[1]), trim($sm[2])];
        }

        return [null, $clean];
    }

    protected function detectBranchScopeInBlock(string $block, string $brand): ?string
    {
        $lower = mb_strtolower($block);
        $hasOldAirport = str_contains($lower, 'old airport');
        $hasWakrah = str_contains($lower, 'wakrah');

        if (str_contains($lower, 'both branches') || str_contains($lower, 'all branches') || ($hasOldAirport && $hasWakrah)) {
            return 'All Branches';
        }
        if ($hasOldAirport) {
            return 'Old Airport';
        }
        if ($hasWakrah) {
            return 'Al Wakrah';
        }
        if (str_contains($lower, 'home service')) {
            return 'Home Service';
        }
        if ($brand === ContentCalendarBrand::RITUALS) {
            return 'Pakistan E-Commerce';
        }

        return null;
    }

    /**
     * Extract a labeled field value up to the next recognized field label or end of block.
     *
     * @param  list<string>  $labels
     */
    protected function extractLabeledField(string $block, array $labels): ?string
    {
        $stopLabels = [
            'Footage', 'Visual Hook', 'Visual', 'Video File', 'Video', 'Clip', 'B-Roll', 'Shot',
            'On-Screen Copy', 'On-Screen Text', 'Copy', 'Text Hook', 'Hook Text', 'Text', 'Caption', 'Script',
            'Verified 5★ Review', 'Verified 5\* Review', 'Verified 5★', 'Verified 5\*', 'Verified 5',
            '5★ Review', '5-Star Review', 'Review', 'Social Proof', 'Proof',
            'Engagement Sticker', 'Sticker', 'Poll', 'Question Box', 'Slider', 'Price\/Offer', 'Offer & DM', 'Offer',
            'DM CTA', 'CTA', 'Call to Action', 'Core Concept', 'Concept', 'Asset', 'File', 'Branch', 'Branches', 'Location', 'Scope',
            'Pillar', 'Content Pillar', 'Service', 'Topic',
            'Recommended Cover Image', 'Cover Image', 'Final IG Cover Lockup', 'IG Cover Lockup', 'Cover Lockup', 'Lockup',
            'V', 'T', 'Template',
        ];

        $labelAlt = implode('|', $labels);
        $stopAlt = implode('|', $stopLabels);

        $regex = '/(?:^|[\n|;])\s*(?:' . $labelAlt . ')\s*:\s*(.+?)(?=(?:[\n|;]\s*(?:' . $stopAlt . ')\s*:)|\s+(?:' . $stopAlt . ')\s*:|$)/isu';
        if (preg_match($regex, $block, $m)) {
            $val = trim(preg_replace('/\s+/', ' ', $m[1]) ?? $m[1]);
            $val = trim($val, " \t\n\r|;");

            return $val !== '' ? $val : null;
        }

        $inlineRegex = '/(?:^|\s)(?:' . $labelAlt . ')\s*:\s*(.+?)(?=(?:[\n|;]\s*(?:' . $stopAlt . ')\s*:)|\s+(?:' . $stopAlt . ')\s*:|$)/isu';
        if (preg_match($inlineRegex, $block, $m2)) {
            $val = trim(preg_replace('/\s+/', ' ', $m2[1]) ?? $m2[1]);
            $val = trim($val, " \t\n\r|;");

            return $val !== '' ? $val : null;
        }

        return null;
    }

    /**
     * Resolve a calendar date string (e.g. "23 Dec", "Fri, 25 Dec", "1 Jan", "28 Dec 2026")
     * with deterministic December -> January year rollover.
     */
    protected function resolveDateWithRollover(string $rawDate, int $startYear, ?Carbon &$previousDate, int $dayNum): Carbon
    {
        $clean = trim(preg_replace('/^(?:Mon|Tue|Tues|Wed|Thu|Thur|Thurs|Fri|Sat|Sun)[a-z]*,?\s+/i', '', $rawDate) ?? $rawDate);

        $explicitYear = null;
        if (preg_match('/\b(20\d{2})\b/', $clean, $ym)) {
            $explicitYear = (int) $ym[1];
            $clean = trim(str_replace($ym[0], '', $clean));
        }

        $day = null;
        $month = null;

        if (preg_match('/^(\d{1,2})\s+([A-Za-z]{3,9})$/', $clean, $dm)) {
            $day = (int) $dm[1];
            $month = self::MONTH_MAP[strtolower($dm[2])] ?? null;
        } elseif (preg_match('/^([A-Za-z]{3,9})\s+(\d{1,2}),?$/', $clean, $md)) {
            $month = self::MONTH_MAP[strtolower($md[1])] ?? null;
            $day = (int) $md[2];
        }

        if ($day !== null && $month !== null) {
            $year = $explicitYear ?? ($previousDate ? (int) $previousDate->year : $startYear);
            $maxDay = Carbon::createFromDate($year, $month, 1)->daysInMonth;
            $candidate = Carbon::createFromDate($year, $month, max(1, min($day, $maxDay)))->startOfDay();

            if ($explicitYear === null && $previousDate !== null && $candidate->lt($previousDate->copy()->subDays(60))) {
                $nextYear = $year + 1;
                $nextMaxDay = Carbon::createFromDate($nextYear, $month, 1)->daysInMonth;
                $candidate = Carbon::createFromDate($nextYear, $month, max(1, min($day, $nextMaxDay)))->startOfDay();
            }

            $previousDate = $candidate->copy();

            return $candidate;
        }

        if ($previousDate !== null) {
            $fallback = $previousDate->copy()->addDay();
            $previousDate = $fallback->copy();

            return $fallback;
        }

        $fallbackMonth = 1;
        $fallbackYear = $startYear;
        if ($this->fallbackMonthKey !== null && preg_match('/^(\d{4})-(\d{2})$/', $this->fallbackMonthKey, $fm)) {
            $fallbackYear = (int) $fm[1];
            $fallbackMonth = max(1, min(12, (int) $fm[2]));
        }

        $fallback = Carbon::createFromDate($fallbackYear, $fallbackMonth, 1)->addDays(max(0, $dayNum - 1))->startOfDay();
        $previousDate = $fallback->copy();

        return $fallback;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array{0: ?string, 1: ?string}
     */
    protected function computeDateRange(array $items): array
    {
        $dates = array_values(array_filter(array_map(static fn (array $item) => $item['scheduled_date'] ?? null, $items)));
        if (empty($dates)) {
            return [null, null];
        }
        sort($dates);

        return [$dates[0], $dates[count($dates) - 1]];
    }

    /**
     * Format a clean human-readable date range label (e.g. `25 Dec 2026 – 28 Dec 2026`).
     */
    protected function formatDateRangeLabel(?string $start, ?string $end): ?string
    {
        if (! $start || ! $end) {
            return null;
        }

        try {
            $s = Carbon::parse($start)->format('j M Y');
            $e = Carbon::parse($end)->format('j M Y');

            return $s === $e ? $s : "{$s} – {$e}";
        } catch (Throwable) {
            return "{$start} – {$end}";
        }
    }
}
