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

        [$rawText, $pagesTokens, $method] = $this->extractDocumentFromPdf($filePath);
        if (trim($rawText) === '' && empty($pagesTokens)) {
            throw new RuntimeException('Could not extract readable text from this PDF. Please make sure the PDF contains selectable text (not a flat scanned image).');
        }

        return $this->parseDocument($rawText, $pagesTokens, $options, $method);
    }

    /**
     * Parse raw extracted text into structured Stories or Reels data for either brand.
     *
     * @param  array{brand?: ?string, plan_type?: ?string, start_year?: ?int}  $options
     * @return array<string, mixed>
     */
    public function parseText(string $rawText, array $options = []): array
    {
        return $this->parseDocument($rawText, [], $options, 'raw_text');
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

        return $this->parseDocument($visualText, $pagesTokens, $options, 'coordinates');
    }

    /**
     * Core orchestration pipeline with smart auto-detection and automatic opposite-type recovery.
     *
     * @param  list<list<array{x: float, y: float, text: string}>>  $pagesTokens
     * @param  array{brand?: ?string, plan_type?: ?string, start_year?: ?int}  $options
     * @return array<string, mixed>
     */
    protected function parseDocument(string $rawText, array $pagesTokens, array $options, string $method): array
    {
        $text = $this->normalizeText($rawText);
        if ($text === '' && ! empty($pagesTokens)) {
            $text = $this->normalizeText($this->buildVisualTextFromPages($pagesTokens));
        }

        if ($text === '') {
            throw new RuntimeException('Uploaded PDF contains no parseable text.');
        }

        $detectedBrand = $this->detectBrand($text);
        $detectedPlanType = $this->detectPlanType($text);

        $rawBrandOpt = isset($options['brand']) ? strtolower(trim((string) $options['brand'])) : '';
        $requestedBrand = in_array($rawBrandOpt, ContentCalendarBrand::keys(), true) ? $rawBrandOpt : null;

        $rawPlanOpt = isset($options['plan_type']) ? strtolower(trim((string) $options['plan_type'])) : '';
        $requestedPlanType = in_array($rawPlanOpt, [ContentCalendarBrand::PLAN_STORIES, ContentCalendarBrand::PLAN_REELS], true)
            ? $rawPlanOpt
            : null;

        $brand = $requestedBrand ?? $detectedBrand;
        $planType = $requestedPlanType ?? $detectedPlanType;

        $inferredYear = $this->inferStartYear($text);
        $startYear = ! empty($options['start_year']) && is_numeric($options['start_year'])
            ? max(2020, min(2040, (int) $options['start_year']))
            : $inferredYear;

        $result = $this->runParserFor($brand, $planType, $text, $pagesTokens, $startYear);
        $autoRecoveredPlanType = false;

        // Smart recovery: if selected Plan Type yields 0 days/items while the opposite Plan Type succeeds cleanly,
        // automatically recover to the valid Plan Type and inform the user clearly.
        if ((int) ($result['days_count'] ?? 0) === 0 || (int) ($result['items_count'] ?? 0) === 0) {
            $oppositePlanType = $planType === ContentCalendarBrand::PLAN_REELS
                ? ContentCalendarBrand::PLAN_STORIES
                : ContentCalendarBrand::PLAN_REELS;

            $altResult = $this->runParserFor($brand, $oppositePlanType, $text, $pagesTokens, $startYear);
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

        $brandMeta = ContentCalendarBrand::meta($brand);

        return array_merge($result, [
            'brand' => $brand,
            'brand_label' => $brandMeta['label'],
            'detected_brand' => $detectedBrand,
            'plan_type' => $planType,
            'detected_plan_type' => $detectedPlanType,
            'auto_recovered_plan_type' => $autoRecoveredPlanType,
            'start_year' => $startYear,
            'inferred_year' => $inferredYear,
            'extraction_method' => $method,
        ]);
    }

    /**
     * @param  list<list<array{x: float, y: float, text: string}>>  $pagesTokens
     * @return array<string, mixed>
     */
    protected function runParserFor(string $brand, string $planType, string $text, array $pagesTokens, int $startYear): array
    {
        if ($planType === ContentCalendarBrand::PLAN_REELS) {
            if (! empty($pagesTokens)) {
                $coordResult = $this->parseReelsFromCoordinates($pagesTokens, $brand, $startYear);
                if ($coordResult !== null && $coordResult['items_count'] > 0) {
                    return $coordResult;
                }
            }

            return $this->parseReelsPlan($text, $brand, $startYear);
        }

        if ($brand === ContentCalendarBrand::RITUALS) {
            if (! empty($pagesTokens)) {
                $coordResult = $this->parseRitualsStoriesFromCoordinates($pagesTokens, $startYear);
                if ($coordResult !== null && $coordResult['days_count'] > 0 && $coordResult['items_count'] > 0) {
                    return $coordResult;
                }
            }

            return $this->parseRitualsStoriesPlan($text, $startYear);
        }

        if (! empty($pagesTokens)) {
            $coordResult = $this->parseSalonStoriesFromCoordinates($pagesTokens, $startYear);
            if ($coordResult !== null && $coordResult['days_count'] > 0 && $coordResult['items_count'] > 0) {
                return $coordResult;
            }
        }

        return $this->parseSalonStoriesPlan($text, $startYear);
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
                $tokens = [];
                try {
                    $dataTm = $page->getDataTm();
                    foreach ($dataTm as $entry) {
                        if (! is_array($entry) || count($entry) < 2) {
                            continue;
                        }
                        $tm = is_array($entry[0]) ? $entry[0] : [];
                        $rawStr = $this->cleanTokenString((string) $entry[1]);
                        if (trim($rawStr) === '') {
                            continue;
                        }
                        $tokens[] = [
                            'x' => (float) ($tm[4] ?? 0.0),
                            'y' => (float) ($tm[5] ?? 0.0),
                            'text' => $rawStr,
                        ];
                    }
                } catch (Throwable) {
                    $tokens = [];
                }

                if (! empty($tokens)) {
                    $tokens = $this->normalizePageCoordinateOrientation($tokens);
                    $pagesTokens[] = $tokens;
                }

                $pageText = trim((string) $page->getText());
                if ($pageText !== '') {
                    $fallbackTextChunks[] = $pageText;
                }
            }

            $visualText = ! empty($pagesTokens) ? $this->buildVisualTextFromPages($pagesTokens) : '';
            $rawText = $visualText !== '' ? $visualText : trim(implode("\n\n", $fallbackTextChunks));

            if ($rawText === '') {
                $rawText = trim((string) $pdf->getText());
            }

            if ($rawText !== '' || ! empty($pagesTokens)) {
                $method = ! empty($pagesTokens) ? 'smalot/pdfparser:coordinates' : 'smalot/pdfparser:text';

                return [$rawText, $pagesTokens, $method];
            }
        } catch (Throwable $e) {
            $smalotError = $e->getMessage();
        }

        $fallback = $this->tryPdftotextFallback($filePath);
        if ($fallback !== null && trim($fallback) !== '') {
            return [$fallback, [], 'pdftotext:-layout'];
        }

        if ($smalotError !== null) {
            throw new RuntimeException('Unable to read PDF file: ' . $smalotError);
        }

        return ['', [], 'smalot/pdfparser'];
    }

    /**
     * Ensure descending Y always corresponds to top-to-bottom reading order on a page.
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
        $day1Y = null;
        $day2Y = null;

        foreach ($tokens as $tok) {
            if ($tok['y'] < -1.0) {
                $negativeCount++;
            }
            $t = trim($tok['text']);
            if ($headerY === null && preg_match('/^(?:Story\s*1|Theme|Pillar|Finalized\s+Reel|0-3s\s+Hook)/i', $t)) {
                $headerY = $tok['y'];
            }
            if ($day1Y === null && preg_match('/^(?:Day\s*1\b|D1\b)/i', $t)) {
                $day1Y = $tok['y'];
            }
            if ($day2Y === null && preg_match('/^(?:Day\s*2\b|D2\b)/i', $t)) {
                $day2Y = $tok['y'];
            }
        }

        $invertY = false;
        if ($negativeCount > count($tokens) * 0.6) {
            $invertY = true;
        } elseif ($headerY !== null && $day1Y !== null && $headerY < $day1Y - 5.0) {
            $invertY = true;
        } elseif ($day1Y !== null && $day2Y !== null && $day1Y < $day2Y - 5.0) {
            $invertY = true;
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

    protected function inferStartYear(string $text): int
    {
        if (preg_match('/\b(?:jan|feb|mar|apr|may|jun|jul|aug|sep|sept|oct|nov|dec)[a-z]*\s+(20\d{2})\b/i', $text, $m)) {
            return (int) $m[1];
        }
        if (preg_match('/\b(202\d|203\d)\b/', $text, $m)) {
            return (int) $m[1];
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
        return preg_match('/^(?:page\s+\d+(?:\s*(?:of|\/)\s*\d+)?|\d+\s*\/\s*\d+|-\s*\d+\s*-)$/i', $trimmed) === 1;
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
                $second = $m[2];
                if (in_array($second, self::STANDALONE_UPPER_WORDS, true)) {
                    return $m[0];
                }

                return $m[1] . $second;
            },
            $out
        ) ?? $out;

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

        // Extract Verified 5★ Review / Social Proof cleanly if present
        $review = null;
        if (preg_match('/(Verified\s*5\s*[★*☆]?(?:\s*Review)?(?:\s*\([^)]+\))?\s*:\s*.+)$/iu', $working, $rm, PREG_OFFSET_CAPTURE)) {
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
    // FORMAT 1 — LALEEN BEAUTY SALON 30-DAY 5-STORY PLAN (ZERO BLEED / DUPLICATION)
    // =========================================================================

    /**
     * Reconstruct clean page-ordered lines from coordinates for Salon 5-Story PDFs,
     * preserving wrapped Day banners and page-split S3/S4 rows, then parse cleanly.
     *
     * @param  list<list<array{x: float, y: float, text: string}>>  $pagesTokens
     * @return array<string, mixed>|null
     */
    protected function parseSalonStoriesFromCoordinates(array $pagesTokens, int $startYear): ?array
    {
        $reconstructedLines = [];

        foreach ($pagesTokens as $pageTokens) {
            $lines = $this->groupTokensIntoLines($pageTokens, 3.8);
            foreach ($lines as $line) {
                $t = trim($line['text']);
                if ($t === '') {
                    continue;
                }
                // Strip repeated table header lines that can split Day 29's S3/S4 across a page break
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
        $parsed = $this->parseSalonStoriesPlan($joined, $startYear);

        return $parsed['days_count'] > 0 ? $parsed : null;
    }

    protected function isSalonStoryTableHeaderLine(string $line): bool
    {
        return preg_match('/^(?:Slot(?:\s*\/\s*Time)?\s+(?:Time\s+)?Template\b|Slot\s+Template\s+(?:Footage|Content|Details)|Time\s+Template\s+Footage|Laleen\s+Beauty\s+Salon\s*[-—–]\s*30-Day\s+5-Story)/i', $line) === 1;
    }

    /**
     * @return array<string, mixed>
     */
    protected function parseSalonStoriesPlan(string $text, int $startYear): array
    {
        $defaults = ContentCalendarBrand::meta(ContentCalendarBrand::SALON)['default_slot_times'];
        $notes = [];
        $days = [];
        $seenDayNumbers = [];
        $duplicatesSkipped = 0;

        // Clean repeated table headers that might appear mid-day (e.g. Day 29 split across pages)
        $cleanLines = [];
        foreach (explode("\n", $text) as $rawLine) {
            $t = trim($rawLine);
            if ($this->isSalonStoryTableHeaderLine($t)) {
                continue;
            }
            $cleanLines[] = $t;
        }
        $cleanText = implode("\n", $cleanLines);

        // Locate every Day N header — tolerates wrapped date "(5 Jan)" on the next line
        // and wrapped theme/Stack/DM lines on Days 14, 16, 17, 19, 28, 29
        $dateFrag = '(?:\d{1,2}\s+(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*(?:\s+\d{4})?|(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*\s+\d{1,2}(?:,?\s+\d{4})?)';
        $pattern = '/(?:^|\n)\s*Day\s+(\d{1,2})\s*(?:\n\s*)?(?:\(\s*(' . $dateFrag . ')\s*\)|[-:|·•]\s*(' . $dateFrag . '))\s*(?:[-:|·•]\s*)?([^\n]*)/iu';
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
            $blockStart = $matches[0][$i][1] + strlen($matches[0][$i][0]);
            $blockEnd = ($i + 1 < $totalMatches) ? $matches[0][$i + 1][1] : strlen($cleanText);
            $blockBody = trim(substr($cleanText, $blockStart, $blockEnd - $blockStart));

            if (isset($seenDayNumbers[$dayNum])) {
                $duplicatesSkipped++;
                continue;
            }
            $seenDayNumbers[$dayNum] = true;

            // Combine header line + any immediately wrapped theme/Stack/DM lines before S1 / Story 1
            $preSlotText = $headerRest;
            $slotsBody = $blockBody;
            if (preg_match('/^(.*?)(?=(?:^|\n)\s*(?:S[1-5]\b|Story\s*[1-5]\b))/is', $blockBody, $preMatch)) {
                $extraHeader = trim($preMatch[1]);
                if ($extraHeader !== '') {
                    $preSlotText = trim($preSlotText . ' ' . preg_replace('/\s+/', ' ', $extraHeader));
                }
                $slotsBody = trim(substr($blockBody, strlen($preMatch[0])));
            }

            $stackCode = null;
            if (preg_match('/(?:[·•|]\s*)?Stack\s*:\s*([0-9A-Za-z\s,+\/·•\-]{2,50}?)(?=\s*(?:[·•|]\s*)?DM\s*:|\s*$|\n)/iu', $preSlotText, $sm)) {
                $stackRaw = preg_replace('/[·•|]+/', ' ', $sm[1]) ?? $sm[1];
                $stackCode = trim(preg_replace('/\s+/', ' ', $stackRaw) ?? $stackRaw);
                $preSlotText = trim(str_replace($sm[0], ' ', $preSlotText));
            }

            $dmKeyword = null;
            if (preg_match('/(?:[·•|]\s*)?DM\s*:\s*([A-Za-z0-9_\-\s]{1,32}?)(?=\s*(?:[·•|]\s*)?Stack\s*:|\s*$|\n)/iu', $preSlotText, $dm)) {
                $dmKeyword = strtoupper(trim($dm[1]));
                $preSlotText = trim(str_replace($dm[0], ' ', $preSlotText));
            }

            // Strip any table header noise or leading/trailing separators from theme
            $theme = trim((string) preg_replace('/\b(?:Slot|Time|Template|Footage|On-Screen Copy|Copy|Review|Sticker)\b.*$/i', '', $preSlotText));
            $theme = trim(preg_replace('/\s+/', ' ', $theme) ?? $theme);
            $theme = trim($theme, " \t\n\r-:|·•");

            $scheduledDate = $this->resolveDateWithRollover($rawDate, $startYear, $prevDate, $dayNum);
            $stackTokens = $stackCode ? array_values(array_filter(preg_split('/[\s,|\/·•]+/u', $stackCode) ?: [])) : [];

            $slots = $this->extractSalonStorySlots($slotsBody !== '' ? $slotsBody : $blockBody, $defaults, $stackTokens, $dmKeyword);

            $days[] = [
                'day_number' => $dayNum,
                'scheduled_date' => $scheduledDate->toDateString(),
                'phase' => null,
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
            $notes[] = 'No Salon 5-Story day headers (e.g. "Day 1 (23 Dec) - Theme") were detected in this PDF.';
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
     * Extract Salon S1–S5 slots with zero prefix bleed and zero S3 review duplication.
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
        // Match slot anchors S1..S5 or Story 1..Story 5 at line start (tolerating ·/•/-/: between S3 and 6:30 PM,
        // and tolerating newline wrap between "S3" and "· 6:30 PM 3A")
        $slotPattern = '/(?:^|\n)\s*(?:S|Story\s*)([1-5])\b(?:\s*(?:\n\s*)?[·•\-:|]?\s*\(?\s*(\d{1,2}:\d{2}\s*(?:AM|PM)(?:\s*(?:QAT|AST|PKT))?)\s*\)?)?\s*[·•\-:|]?\s*/iu';
        preg_match_all($slotPattern, $blockBody, $slotMatches, PREG_OFFSET_CAPTURE);

        $slotsByNumber = [];
        $count = count($slotMatches[0]);

        for ($j = 0; $j < $count; $j++) {
            $slotNum = (int) $slotMatches[1][$j][0];
            if ($slotNum < 1 || $slotNum > 5 || isset($slotsByNumber[$slotNum])) {
                continue;
            }

            $rawTime = trim((string) $slotMatches[2][$j][0]);
            $startPos = $slotMatches[0][$j][1] + strlen($slotMatches[0][$j][0]);
            $endPos = ($j + 1 < $count) ? $slotMatches[0][$j + 1][1] : strlen($blockBody);
            $slotBody = trim(substr($blockBody, $startPos, $endPos - $startPos));

            // Stop cleanly at any section divider
            if (preg_match('/\n\s*(?:Phase\s*[12]\s*[:\-]|Part\s*\d+\s*[:\-])/i', $slotBody, $cut, PREG_OFFSET_CAPTURE)) {
                $slotBody = trim(substr($slotBody, 0, $cut[0][1]));
            }

            // Strip any leading bullets/time/template prefixes cleanly before field splitting
            if ($rawTime === '' && preg_match('/^[·•\-:|]?\s*\(?\s*(\d{1,2}:\d{2}\s*(?:AM|PM)(?:\s*(?:QAT|AST|PKT))?)\s*\)?\s*[·•\-:|]?\s*/iu', $slotBody, $tm)) {
                $rawTime = trim($tm[1]);
                $slotBody = trim(substr($slotBody, strlen($tm[0])));
            }

            $scheduledTime = $rawTime !== ''
                ? strtoupper(trim(preg_replace('/\s+/', ' ', $rawTime) ?? $rawTime))
                : ($defaultTimes[$slotNum] ?? null);

            $templateCode = null;
            if (preg_match('/^(?:Template\s*:\s*)?([1-5][A-Z]{1,2})\b(?:\s*\([^)\n]{2,28}\))?\s*[·•\-:|]?\s*/iu', $slotBody, $tcm)) {
                $templateCode = strtoupper(trim($tcm[1]));
                $slotBody = trim(substr($slotBody, strlen($tcm[0])));
            } elseif (! empty($stackTokens[$slotNum - 1])) {
                $templateCode = strtoupper($stackTokens[$slotNum - 1]);
            }

            // Strip any lingering leaked prefix like "· 6:30 PM 3A" or "S3 · 6:30 PM" inside the body
            $slotBody = $this->stripSalonSlotPrefixBleed($slotBody);

            $parsedFields = $this->splitSalonSlotFieldsCleanly($slotBody, $dayDmKeyword);

            $slotsByNumber[$slotNum] = array_merge([
                'slot_number' => $slotNum,
                'scheduled_time' => $scheduledTime,
                'template_code' => $templateCode,
                'phase' => null,
            ], $parsedFields);
        }

        ksort($slotsByNumber);

        return array_values($slotsByNumber);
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

        // 1. Extract Engagement Sticker / Sticker (and remove from working text)
        $stopAfterSticker = '(?=\s+(?:Footage|Visual|Video|Copy|On-Screen\s*(?:Copy|Text)|Verified\s*5|5★|5-Star)\s*:|$)';
        if (preg_match('/\b(?:Engagement\s+)?Sticker\s*:\s*(.+?)' . $stopAfterSticker . '/iu', $working, $m, PREG_OFFSET_CAPTURE)) {
            $sticker = $this->sanitizeSlotFieldValue($m[1][0]);
            $working = $this->removeSpan($working, $m[0][1], strlen($m[0][0]));
        }

        // 2. Extract Offer / Price/Offer if no Sticker yet (e.g. S4 "Offer: Only 8 slots left — DM HAIR")
        if ($sticker === null && preg_match('/\b(?:Price\/Offer|Offer\s*&\s*DM|Offer)\s*:\s*(.+?)' . $stopAfterSticker . '/iu', $working, $m, PREG_OFFSET_CAPTURE)) {
            $sticker = $this->sanitizeSlotFieldValue($m[1][0]);
            $working = $this->removeSpan($working, $m[0][1], strlen($m[0][0]));
        }

        // 3. Extract Verified 5★ Review (handles BOTH "Verified 5★ Review: ..." AND "Verified 5★ (Branch - Reviewer): \"Quote\" + logo outro")
        $stopAfterReview = '(?=\s+(?:Copy|On-Screen\s*(?:Copy|Text)|Footage|Visual|Engagement\s+Sticker|Sticker|Offer|Price\/Offer)\s*:|$)';
        if (preg_match('/\b(Verified\s*5\s*[★*☆]?(?:\s*Review)?(?:\s*\([^)]+\))?\s*:\s*.+?)' . $stopAfterReview . '/iu', $working, $m, PREG_OFFSET_CAPTURE)) {
            $review = $this->sanitizeSlotFieldValue($m[1][0]);
            $working = $this->removeSpan($working, $m[0][1], strlen($m[0][0]));
        } elseif (preg_match('/\b(?:5★|5-Star|5\*)\s*Review\s*:\s*(.+?)' . $stopAfterReview . '/iu', $working, $m, PREG_OFFSET_CAPTURE)) {
            $review = $this->sanitizeSlotFieldValue($m[1][0]);
            $working = $this->removeSpan($working, $m[0][1], strlen($m[0][0]));
        }

        // 4. Extract explicit Copy / On-Screen Copy (stopping cleanly before Footage/Sticker/Verified 5)
        $stopAfterCopy = '(?=\s+(?:Footage|Visual|Video|Clip|B-Roll|Shot|Verified\s*5|5★|5-Star|Engagement\s+Sticker|Sticker|Price\/Offer|Offer)\s*:|$)';
        if (preg_match('/\b(?:On-Screen\s*(?:Copy|Text)|Copy|Text)\s*:\s*(.+?)' . $stopAfterCopy . '/iu', $working, $m, PREG_OFFSET_CAPTURE)) {
            $onScreenCopy = $this->sanitizeSlotFieldValue($m[1][0]);
            $working = $this->removeSpan($working, $m[0][1], strlen($m[0][0]));
        }

        // 5. Extract explicit Footage / Visual (stopping cleanly before Copy or Verified 5)
        $stopAfterFootage = '(?=\s+(?:On-Screen\s*(?:Copy|Text)|Copy|Text|Verified\s*5|5★|5-Star|Engagement\s+Sticker|Sticker|Price\/Offer|Offer)\s*:|$)';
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
     * and `Part 4: Locked Cover Schedule`.
     *
     * @param  list<list<array{x: float, y: float, text: string}>>  $pagesTokens
     * @return array<string, mixed>|null
     */
    protected function parseReelsFromCoordinates(array $pagesTokens, string $brand, int $startYear): ?array
    {
        // Flatten pages into visual lines while tracking whether we crossed into Part 4
        $mainPageLines = [];
        $coverPageLines = [];
        $inCoverSection = false;

        foreach ($pagesTokens as $pageTokens) {
            $lines = $this->groupTokensIntoLines($pageTokens, 3.8);
            $mainLines = [];
            $coverLines = [];

            foreach ($lines as $line) {
                if (! $inCoverSection && preg_match('/^\s*(?:Part\s*4\b|Locked\s+Cover\s+Schedule|IG\s+Cover\s+Lockup\s+Schedule)/i', $line['text'])) {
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

        if (! empty($coverPageLines) && ! empty($reels)) {
            $coversByDay = $this->extractCoverScheduleFromCoordinateLines($coverPageLines, $reels);

            // Fallback to text-based cover parser if Part 4 wasn't a multi-column header table
            if (empty($coversByDay)) {
                $coverText = implode("\n", array_map(
                    static fn (array $pageL): string => implode("\n", array_map(static fn (array $l): string => $l['text'], $pageL)),
                    $coverPageLines
                ));
                $coversByDay = $this->parseCoverScheduleSection($coverText, $reels);
            }

            foreach ($reels as &$reel) {
                $dNum = (int) $reel['day_number'];
                if (isset($coversByDay[$dNum])) {
                    $reel['cover_image_notes'] = $coversByDay[$dNum]['cover_image_notes'];
                    $reel['cover_lockup_category'] = $coversByDay[$dNum]['cover_lockup_category'];
                    $reel['cover_lockup_title'] = $coversByDay[$dNum]['cover_lockup_title'];
                    $coversAttached++;
                }
            }
            unset($reel);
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
                $detected = $this->detectReelsHeaderColumns($lines[$i]['tokens']);
                if ($detected === null && $i + 1 < $lineCount && abs($lines[$i]['y'] - $lines[$i + 1]['y']) <= 16.0) {
                    $detected = $this->detectReelsHeaderColumns(array_merge($lines[$i]['tokens'], $lines[$i + 1]['tokens']));
                    if ($detected !== null) {
                        $skipIdx[$i + 1] = true;
                    }
                }

                if ($detected !== null) {
                    $headerIdx = $i;
                    $skipIdx[$i] = true;

                    $bodyTokens = [];
                    for ($k = $i + 1; $k < $lineCount; $k++) {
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

                // Stop collecting Part 2 table rows when Part 3 (e.g. Execution Checklist / Filming Guide) begins
                if (preg_match('/^\s*Part\s*[35]\b/i', $fullText)) {
                    if ($currentRow !== null) {
                        $rawRows[] = $currentRow;
                        $currentRow = null;
                    }
                    $activeCols = null;
                    break;
                }

                // Skip repeated table headers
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

                // New Reel row starts when column 0 matches `D1`..`D30` or `Day 1`..`Day 30`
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

            // Reconstruct date across wrapped lines like "D1\nFri, 25\nDec"
            $dayDateText = trim(preg_replace('/\s+/', ' ', ($byRole['day_date'] ?? '') . ' ' . ($byRole['date'] ?? '')) ?? '');
            $rawDate = '';
            $dateFrag = '(?:\d{1,2}\s+(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*(?:\s+\d{4})?|(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*\s+\d{1,2}(?:,?\s+\d{4})?)';
            if (preg_match('/(' . $dateFrag . ')/i', $dayDateText, $dateM)) {
                $rawDate = trim($dateM[1]);
            }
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
                    $pillar = $psLines[0];
                    $serviceOrTopic = trim(implode(' ', array_slice($psLines, 1)));
                } else {
                    $flatPs = trim(preg_replace('/\s+/', ' ', $byRole['pillar_service']) ?? '');
                    [$pillar, $serviceOrTopic] = $this->splitPillarAndTopic($flatPs, $byRole['pillar_service'], $dayNum);
                }
            }

            // Hook (V: / T:) + Concept/Asset/Branch
            $hookBlock = trim(($byRole['hook'] ?? '') . "\n" . ($byRole['concept_asset'] ?? ''));
            $hookVisual = $this->extractLabeledField($hookBlock, ['V', 'Visual Hook', '0-3s Visual', 'Visual']);
            $hookText = $this->extractLabeledField($hookBlock, ['T', 'Text Hook', 'On-Screen Text', '0-3s Text', 'Hook Text']);
            $assetRaw = $this->extractLabeledField($hookBlock, ['Asset', 'File', 'Video File', 'Clip']);
            if ($assetRaw === null && preg_match('/([A-Za-z0-9][A-Za-z0-9_-]*\.(?:mp4|mov|m4v))/i', $hookBlock, $am)) {
                $assetRaw = $am[1];
            }
            $assetFilename = $this->cleanAssetFilename($assetRaw);

            $branchScope = ! empty($byRole['branch'])
                ? trim(preg_replace('/\s+/', ' ', $byRole['branch']) ?? '')
                : ($this->extractLabeledField($hookBlock, ['Branch', 'Branches', 'Location', 'Scope'])
                    ?? $this->detectBranchScopeInBlock($hookBlock . "\n" . ($byRole['caption'] ?? ''), $brand));

            // Caption & Hashtags
            $captionCol = $byRole['caption'] ?? '';
            $captionRaw = $this->extractLabeledField($captionCol, ['Caption']);
            if ($captionRaw === null && $captionCol !== '') {
                $captionRaw = trim(preg_replace('/\s+/', ' ', $captionCol) ?? '');
            }

            $hashtags = null;
            if ($captionRaw !== null && preg_match_all('/#[A-Za-z0-9_]+/', $captionRaw, $hm) && ! empty($hm[0])) {
                $hashtags = implode(' ', array_values(array_unique($hm[0])));
                $withoutTags = trim((string) preg_replace('/(?:\s*#[A-Za-z0-9_]+)+$/', '', $captionRaw));
                if ($withoutTags !== '') {
                    $captionRaw = $withoutTags;
                }
            }

            // DM CTA (with broken uppercase token repair e.g. GIVEAW\nAY -> GIVEAWAY)
            $dmCtaRaw = $byRole['dm_cta'] ?? $this->extractLabeledField($captionCol . "\n" . $hookBlock, ['DM CTA', 'CTA', 'Call to Action']);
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
     * Detect multi-column Reels table headers (e.g., Day/Date | Pillar & Service | 0-3s Hook | Core Concept, Asset | Caption | DM CTA).
     *
     * @param  list<array{x: float, y: float, text: string}>  $tokens
     * @return array{roles: list<string>, xs: list<float>}|null
     */
    protected function detectReelsHeaderColumns(array $tokens): ?array
    {
        usort($tokens, static fn (array $a, array $b): int => $a['x'] <=> $b['x']);

        // Group closely adjacent tokens on the header line into header cell labels (gap > 16pt starts a new column header)
        $clusters = [];
        foreach ($tokens as $tok) {
            $t = trim($tok['text']);
            if ($t === '') {
                continue;
            }
            $lastIdx = count($clusters) - 1;
            if ($lastIdx >= 0) {
                $prev = $clusters[$lastIdx];
                $estPrevEnd = $prev['end_x'];
                if ($tok['x'] - $estPrevEnd <= 14.0) {
                    $clusters[$lastIdx]['text'] .= ' ' . $t;
                    $clusters[$lastIdx]['end_x'] = max($estPrevEnd, $tok['x'] + max(12.0, strlen($t) * 4.5));
                    continue;
                }
            }
            $clusters[] = [
                'x' => $tok['x'],
                'end_x' => $tok['x'] + max(12.0, strlen($t) * 4.5),
                'text' => $t,
            ];
        }

        if (count($clusters) < 3) {
            return null;
        }

        $roles = [];
        $xs = [];
        $recognizedCount = 0;

        foreach ($clusters as $cl) {
            $label = mb_strtolower(trim($cl['text']));
            $role = null;

            if (preg_match('/^(?:day|day\s*\/?\s*date|d#)$/', $label) || (str_contains($label, 'day') && str_contains($label, 'date'))) {
                $role = 'day_date';
            } elseif (preg_match('/^date$/', $label)) {
                $role = 'date';
            } elseif (str_contains($label, 'pillar') && (str_contains($label, 'service') || str_contains($label, 'topic') || str_contains($label, 'offer'))) {
                $role = 'pillar_service';
            } elseif (str_contains($label, 'pillar')) {
                $role = 'pillar';
            } elseif (str_contains($label, 'service') || str_contains($label, 'topic')) {
                $role = 'service';
            } elseif (str_contains($label, 'hook') || str_contains($label, '0-3s')) {
                $role = 'hook';
            } elseif (str_contains($label, 'asset') || str_contains($label, 'concept') || str_contains($label, 'visual')) {
                $role = 'concept_asset';
            } elseif (str_contains($label, 'branch') || str_contains($label, 'location')) {
                $role = 'branch';
            } elseif (str_contains($label, 'caption') || str_contains($label, 'hashtag')) {
                $role = 'caption';
            } elseif (str_contains($label, 'cta') || str_contains($label, 'dm')) {
                $role = 'dm_cta';
            }

            if ($role !== null) {
                $recognizedCount++;
                // Avoid duplicate role assignment on split words
                if (! in_array($role, $roles, true)) {
                    $roles[] = $role;
                    $xs[] = $cl['x'];
                }
            }
        }

        if ($recognizedCount < 3 || ! in_array('day_date', $roles, true)) {
            return null;
        }

        // Normalize if only 'pillar' or only 'service' matched without the other
        $hasPillar = in_array('pillar', $roles, true);
        $hasService = in_array('service', $roles, true);
        if ($hasPillar && ! $hasService) {
            $roles[array_search('pillar', $roles, true)] = 'pillar_service';
        } elseif ($hasService && ! $hasPillar) {
            $roles[array_search('service', $roles, true)] = 'pillar_service';
        }

        return [
            'roles' => $roles,
            'xs' => $xs,
        ];
    }

    /**
     * Coordinate-aware extractor for `Part 4: Locked Cover Schedule`.
     *
     * @param  list<list<array{y: float, tokens: list<array{x: float, y: float, text: string}>, text: string}>>  $coverPageLines
     * @param  list<array<string, mixed>>  $reels
     * @return array<int, array{cover_image_notes: ?string, cover_lockup_category: ?string, cover_lockup_title: ?string}>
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
                if ($detected === null && $i + 1 < $lineCount && abs($lines[$i]['y'] - $lines[$i + 1]['y']) <= 16.0) {
                    $detected = $this->detectCoverHeaderColumns(array_merge($lines[$i]['tokens'], $lines[$i + 1]['tokens']));
                    if ($detected !== null) {
                        $skipIdx[$i + 1] = true;
                    }
                }

                if ($detected !== null) {
                    $headerIdx = $i;
                    $skipIdx[$i] = true;

                    $bodyTokens = [];
                    for ($k = $i + 1; $k < $lineCount; $k++) {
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

                $parsedDay = $this->extractDayNumberFromCoverPrefix($colTexts[0], $reelDateMap);
                if ($parsedDay !== null) {
                    if ($currentRow !== null) {
                        $rawRows[] = $currentRow;
                    }
                    $currentRow = [
                        'day_number' => $parsedDay,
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
                $byRole[$roleKey] = trim(implode("\n", $row['cols'][$idx] ?? []));
            }

            $coverNotes = isset($byRole['cover_image']) && $byRole['cover_image'] !== ''
                ? trim(preg_replace('/\s+/', ' ', $byRole['cover_image']) ?? '')
                : null;

            [$cat, $title] = $this->splitLockup($byRole['cover_lockup'] ?? '');

            $covers[$dayNum] = [
                'cover_image_notes' => $coverNotes,
                'cover_lockup_category' => $cat,
                'cover_lockup_title' => $title,
            ];
        }

        return $covers;
    }

    /**
     * @param  list<array{x: float, y: float, text: string}>  $tokens
     * @return array{roles: list<string>, xs: list<float>}|null
     */
    protected function detectCoverHeaderColumns(array $tokens): ?array
    {
        usort($tokens, static fn (array $a, array $b): int => $a['x'] <=> $b['x']);

        $clusters = [];
        foreach ($tokens as $tok) {
            $t = trim($tok['text']);
            if ($t === '') {
                continue;
            }
            $lastIdx = count($clusters) - 1;
            if ($lastIdx >= 0 && ($tok['x'] - $clusters[$lastIdx]['end_x']) <= 14.0) {
                $clusters[$lastIdx]['text'] .= ' ' . $t;
                $clusters[$lastIdx]['end_x'] = max($clusters[$lastIdx]['end_x'], $tok['x'] + max(12.0, strlen($t) * 4.5));
                continue;
            }
            $clusters[] = [
                'x' => $tok['x'],
                'end_x' => $tok['x'] + max(12.0, strlen($t) * 4.5),
                'text' => $t,
            ];
        }

        $roles = [];
        $xs = [];
        foreach ($clusters as $cl) {
            $label = mb_strtolower(trim($cl['text']));
            $role = null;
            if (preg_match('/^(?:day|day\s*\/?\s*date|reel)$/', $label)) {
                $role = 'day_date';
            } elseif (preg_match('/^date$/', $label)) {
                $role = 'date';
            } elseif (str_contains($label, 'lockup') || str_contains($label, 'final ig')) {
                $role = 'cover_lockup';
            } elseif (str_contains($label, 'cover') || str_contains($label, 'image') || str_contains($label, 'frame')) {
                $role = 'cover_image';
            }

            if ($role !== null && ! in_array($role, $roles, true)) {
                $roles[] = $role;
                $xs[] = $cl['x'];
            }
        }

        if (! in_array('cover_lockup', $roles, true) && ! in_array('cover_image', $roles, true)) {
            return null;
        }
        if (count($roles) < 3) {
            return null;
        }

        return [
            'roles' => $roles,
            'xs' => $xs,
        ];
    }

    /**
     * Text-based Reels parser (handles linear text, wrapped date cells `D1\nFri, 25\nDec`,
     * rejoined `.mp4` filenames, rejoined `GIVEAWAY`, and space-missing `D125 Dec` covers).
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
        if (preg_match('/(?:^|\n)\s*(?:Part\s*4\b[^\n]*|Locked\s+Cover\s+Schedule[^\n]*|IG\s+Cover\s+Lockup\s+Schedule[^\n]*)/i', $text, $partMatch, PREG_OFFSET_CAPTURE)) {
            $splitPos = $partMatch[0][1];
            $mainText = trim(substr($text, 0, $splitPos));
            $coverSectionText = trim(substr($text, $splitPos));
        }

        // Support wrapped date cells like "D1\nFri, 25\nDec" as well as inline "D1 Fri, 25 Dec" / "Day 1 (25 Dec)"
        $weekdayOpt = '(?:(?:Mon|Tue|Tues|Wed|Thu|Thur|Thurs|Fri|Sat|Sun)[a-z]*,?\s+)?';
        $dateFrag = '(?:\d{1,2}\s+(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*(?:\s+\d{4})?|(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*\s+\d{1,2}(?:,?\s+\d{4})?)';
        $reelPattern = '/(?:^|\n)\s*(?:D|Day\s*)(\d{1,2})\b\s*[-:|(\s]*(' . $weekdayOpt . $dateFrag . ')\)?\s*[-:|]?\s*([^\n]*)/is';
        preg_match_all($reelPattern, $mainText, $matches, PREG_OFFSET_CAPTURE);

        $totalMatches = count($matches[0]);
        $prevDate = null;

        for ($i = 0; $i < $totalMatches; $i++) {
            $dayNum = (int) $matches[1][$i][0];
            if ($dayNum < 1 || $dayNum > 31) {
                continue;
            }
            if (isset($seenDayNumbers[$dayNum])) {
                $duplicatesSkipped++;
                continue;
            }
            $seenDayNumbers[$dayNum] = true;

            $rawDate = trim(preg_replace('/\s+/', ' ', (string) $matches[2][$i][0]) ?? '');
            $firstLineRest = trim((string) $matches[3][$i][0]);
            $blockStart = $matches[0][$i][1] + strlen($matches[0][$i][0]);
            $blockEnd = ($i + 1 < $totalMatches) ? $matches[0][$i + 1][1] : strlen($mainText);
            $blockBody = trim(substr($mainText, $blockStart, $blockEnd - $blockStart));

            // Stop at Part 3 / section dividers
            if (preg_match('/\n\s*Part\s*[35]\b/i', $blockBody, $cut, PREG_OFFSET_CAPTURE)) {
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
            $headerPart = trim((string) preg_replace('/\b(?:V|T|Asset|Caption|DM CTA|Branch)\s*:.*$/is', '', $headerPart));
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
            foreach ($reels as &$reel) {
                $dNum = (int) $reel['day_number'];
                if (isset($coversByDay[$dNum])) {
                    $reel['cover_image_notes'] = $coversByDay[$dNum]['cover_image_notes'];
                    $reel['cover_lockup_category'] = $coversByDay[$dNum]['cover_lockup_category'];
                    $reel['cover_lockup_title'] = $coversByDay[$dNum]['cover_lockup_title'];
                    $coversAttached++;
                }
            }
            unset($reel);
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
     * Extract `day_number` from a cover-row prefix, handling BOTH spaced (`D1 25 Dec`, `Day 1`)
     * and space-missing concatenated PDF tokens (`D125 Dec`, `D327 Dec`, `D428 Dec`).
     *
     * @param  array<int, array{day: int, month: int}>  $reelDateMap
     */
    protected function extractDayNumberFromCoverPrefix(string $prefix, array $reelDateMap): ?int
    {
        $clean = trim($prefix);
        if ($clean === '') {
            return null;
        }

        // Case 1: Space-missing concatenation like "D125 Dec", "D327 Dec", "D428 Dec", "D1215 Jan"
        if (preg_match('/^D(\d{2,4})\s+(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*/i', $clean, $m)) {
            $digits = $m[1];
            $monthNum = self::MONTH_MAP[strtolower($m[2])] ?? 0;

            return $this->disambiguateConcatenatedDayDate($digits, $monthNum, $reelDateMap);
        }

        // Case 2: Normal spaced "D1 25 Dec", "D1", "Day 1 25 Dec"
        if (preg_match('/^(?:D|Day\s*)(\d{1,2})\b/i', $clean, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    /**
     * Split concatenated digits from e.g. `D125 Dec` (`"125"`, Dec) -> `day_number = 1` (with date `25 Dec`).
     *
     * @param  array<int, array{day: int, month: int}>  $reelDateMap
     */
    protected function disambiguateConcatenatedDayDate(string $digits, int $monthNum, array $reelDateMap): ?int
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
                    'exact' => $exactMatch,
                    'in_reels' => isset($reelDateMap[$dayNum]),
                ];
            }
        }

        // Priority 1: Exact match with parsed Reel's day_number + date
        foreach ($candidates as $c) {
            if ($c['exact']) {
                return $c['day_number'];
            }
        }
        // Priority 2: Day number exists in parsed Reels
        foreach ($candidates as $c) {
            if ($c['in_reels']) {
                return $c['day_number'];
            }
        }
        // Priority 3: First valid split (prefers 1-digit day + 2-digit date for 3-digit strings like 125 -> D1 + 25)
        if (! empty($candidates)) {
            return $candidates[0]['day_number'];
        }

        // Fallback if it was simply "D12 Dec" (2 digits = day number only without date day)
        $asDay = (int) $digits;

        return ($asDay >= 1 && $asDay <= 31) ? $asDay : null;
    }

    /**
     * Parse Part 4: Locked Cover Schedule rows (tolerates `D1 25 Dec` AND space-missing `D125 Dec`, `D327 Dec`, `D428 Dec`).
     *
     * @param  list<array<string, mixed>>  $reels
     * @return array<int, array{cover_image_notes: ?string, cover_lockup_category: ?string, cover_lockup_title: ?string}>
     */
    protected function parseCoverScheduleSection(string $coverSectionText, array $reels = []): array
    {
        $reelDateMap = $this->buildReelDayDateMap($reels);
        $covers = [];

        $monthAlt = '(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*';
        // Matches BOTH:
        //   - Space-missing "D125 Dec ...", "D327 Dec ...", "D428 Dec ..."
        //   - Normal "D1 25 Dec ...", "Day 1 (25 Dec) ...", "D1 - ..."
        $pattern = '/(?:^|\n)\s*(?:D(\d{2,4})\s+(' . $monthAlt . ')\b|(?:D|Day\s*)(\d{1,2})\b\s*[-:|(\s]*(?:(?:\d{1,2}\s+' . $monthAlt . '|' . $monthAlt . '\s+\d{1,2})\)?)?)\s*[-:|]?\s*([^\n]*)/i';
        preg_match_all($pattern, $coverSectionText, $matches, PREG_OFFSET_CAPTURE);

        $count = count($matches[0]);
        for ($i = 0; $i < $count; $i++) {
            $concatDigits = trim((string) ($matches[1][$i][0] ?? ''));
            $concatMonth = trim((string) ($matches[2][$i][0] ?? ''));
            $normalDay = trim((string) ($matches[3][$i][0] ?? ''));

            if ($concatDigits !== '') {
                $monthNum = self::MONTH_MAP[strtolower($concatMonth)] ?? 0;
                $dayNum = $this->disambiguateConcatenatedDayDate($concatDigits, $monthNum, $reelDateMap);
            } else {
                $dayNum = (int) $normalDay;
            }

            if ($dayNum === null || $dayNum < 1 || $dayNum > 31 || isset($covers[$dayNum])) {
                continue;
            }

            $firstLine = trim((string) $matches[4][$i][0]);
            $startPos = $matches[0][$i][1] + strlen($matches[0][$i][0]);
            $endPos = ($i + 1 < $count) ? $matches[0][$i + 1][1] : strlen($coverSectionText);
            $rest = trim(substr($coverSectionText, $startPos, $endPos - $startPos));
            $chunk = trim(preg_replace('/\s+/', ' ', $firstLine . ' ' . $rest) ?? '');

            $coverNotes = null;
            $lockupCategory = null;
            $lockupTitle = null;

            $labeledImg = $this->extractLabeledField($firstLine . "\n" . $rest, ['Recommended Cover Image', 'Cover Image', 'Cover']);
            $labeledLockup = $this->extractLabeledField($firstLine . "\n" . $rest, ['Final IG Cover Lockup', 'IG Cover Lockup', 'Cover Lockup', 'Lockup']);

            if ($labeledLockup !== null) {
                [$lockupCategory, $lockupTitle] = $this->splitLockup($labeledLockup);
                $coverNotes = $labeledImg;
            } elseif (preg_match('/\b([A-Z][A-Z0-9 &+\-]{2,26})\s*[\/|]\s*([^|\n]{2,90})$/', $chunk, $lm)) {
                $lockupCategory = trim($lm[1]);
                $lockupTitle = trim($lm[2]);
                $before = trim(substr($chunk, 0, strlen($chunk) - strlen($lm[0])), " \t\n\r-:|");
                $coverNotes = $before !== '' ? $before : $labeledImg;
            } else {
                $coverNotes = $labeledImg ?? ($chunk !== '' ? $chunk : null);
            }

            $covers[$dayNum] = [
                'cover_image_notes' => $coverNotes,
                'cover_lockup_category' => $lockupCategory,
                'cover_lockup_title' => $lockupTitle,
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
            'DM CTA', 'CTA', 'Call to Action', 'Asset', 'File', 'Branch', 'Branches', 'Location', 'Scope',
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

        $fallback = Carbon::createFromDate($startYear, 1, 1)->addDays(max(0, $dayNum - 1))->startOfDay();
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
}
