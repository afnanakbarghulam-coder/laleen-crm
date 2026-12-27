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
     * Extract text from an uploaded PDF (using smalot/pdfparser with optional pdftotext fallback)
     * and parse it into structured 30-day Stories or Reels calendar records.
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

        [$rawText, $method] = $this->extractTextFromPdf($filePath);
        if (trim($rawText) === '') {
            throw new RuntimeException('Could not extract readable text from this PDF. Please make sure the PDF contains selectable text (not a flat scanned image).');
        }

        $parsed = $this->parseText($rawText, $options);
        $parsed['extraction_method'] = $method;

        return $parsed;
    }

    /**
     * Parse raw extracted text into structured Stories or Reels data for either brand.
     *
     * @param  array{brand?: ?string, plan_type?: ?string, start_year?: ?int}  $options
     * @return array<string, mixed>
     */
    public function parseText(string $rawText, array $options = []): array
    {
        $text = $this->normalizeText($rawText);
        if ($text === '') {
            throw new RuntimeException('Uploaded PDF contains no parseable text.');
        }

        $detectedBrand = $this->detectBrand($text);
        $detectedPlanType = $this->detectPlanType($text);

        $brand = ! empty($options['brand']) && in_array($options['brand'], ContentCalendarBrand::keys(), true)
            ? $options['brand']
            : $detectedBrand;

        $planType = ! empty($options['plan_type']) && in_array($options['plan_type'], [ContentCalendarBrand::PLAN_STORIES, ContentCalendarBrand::PLAN_REELS], true)
            ? $options['plan_type']
            : $detectedPlanType;

        $inferredYear = $this->inferStartYear($text);
        $startYear = ! empty($options['start_year']) && is_numeric($options['start_year'])
            ? max(2020, min(2040, (int) $options['start_year']))
            : $inferredYear;

        if ($planType === ContentCalendarBrand::PLAN_REELS) {
            $result = $this->parseReelsPlan($text, $brand, $startYear);
        } elseif ($brand === ContentCalendarBrand::RITUALS) {
            $result = $this->parseRitualsStoriesPlan($text, $startYear);
        } else {
            $result = $this->parseSalonStoriesPlan($text, $startYear);
        }

        $brandMeta = ContentCalendarBrand::meta($brand);

        return array_merge($result, [
            'brand' => $brand,
            'brand_label' => $brandMeta['label'],
            'detected_brand' => $detectedBrand,
            'plan_type' => $planType,
            'detected_plan_type' => $detectedPlanType,
            'start_year' => $startYear,
            'inferred_year' => $inferredYear,
            'extraction_method' => 'raw_text',
        ]);
    }

    /**
     * Extract text using smalot/pdfparser, falling back to pdftotext binary if available.
     *
     * @return array{0: string, 1: string}
     */
    protected function extractTextFromPdf(string $filePath): array
    {
        $smalotError = null;
        try {
            $parser = new SmalotPdfParser();
            $pdf = $parser->parseFile($filePath);
            $pages = $pdf->getPages();
            $chunks = [];
            foreach ($pages as $page) {
                $pageText = trim((string) $page->getText());
                if ($pageText !== '') {
                    $chunks[] = $pageText;
                }
            }
            $combined = trim(implode("\n\n", $chunks));
            if ($combined === '') {
                $combined = trim((string) $pdf->getText());
            }
            if ($combined !== '') {
                return [$combined, 'smalot/pdfparser'];
            }
        } catch (Throwable $e) {
            $smalotError = $e->getMessage();
        }

        // Optional pdftotext fallback if installed on host
        $fallback = $this->tryPdftotextFallback($filePath);
        if ($fallback !== null && trim($fallback) !== '') {
            return [$fallback, 'pdftotext'];
        }

        if ($smalotError !== null) {
            throw new RuntimeException('Unable to read PDF file: ' . $smalotError);
        }

        return ['', 'smalot/pdfparser'];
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

    public function detectBrand(string $text): string
    {
        $lower = mb_strtolower($text);

        $ritualsScore = 0;
        $salonScore = 0;

        foreach (['laleen rituals', 'rituals', 'pakistan', 'pkt', 'pkr', 'waitlist', 'pre-launch warm-up', 'official launch & sales push', '4-story', 'e-commerce', 'ecommerce'] as $kw) {
            if (str_contains($lower, $kw)) {
                $ritualsScore += ($kw === 'laleen rituals' ? 6 : 2);
            }
        }

        foreach (['laleen beauty salon', 'old airport', 'al wakrah', 'wakrah', 'doha', 'qar', '5-story', 'salon'] as $kw) {
            if (str_contains($lower, $kw)) {
                $salonScore += ($kw === 'laleen beauty salon' ? 6 : 2);
            }
        }

        return $ritualsScore > $salonScore
            ? ContentCalendarBrand::RITUALS
            : ContentCalendarBrand::SALON;
    }

    public function detectPlanType(string $text): string
    {
        $lower = mb_strtolower($text);

        $storiesScore = 0;
        $reelsScore = 0;

        foreach (['5-story', '4-story', 'story plan', 'stories plan', 's1 11:30', '11:30 am', '11:00 am', 'story 1', 'story 2', 'story 3', 'story 4', 'engagement sticker', 'stack:'] as $kw) {
            if (str_contains($lower, $kw)) {
                $storiesScore += 2;
            }
        }

        foreach (['reel content plan', 'reels posting plan', 'reels plan', '0-3s hook', 'dm cta', 'cover lockup', 'locked cover schedule', 'final ig cover', 'recommended cover image', 'asset:'] as $kw) {
            if (str_contains($lower, $kw)) {
                $reelsScore += 3;
            }
        }

        if (preg_match('/\bD1\b.{0,25}\b(?:jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)\b/i', $text)) {
            $reelsScore += 4;
        }
        if (preg_match('/\bV:\s*.+\bT:\s*/is', $text)) {
            $reelsScore += 4;
        }

        return $reelsScore > $storiesScore
            ? ContentCalendarBrand::PLAN_REELS
            : ContentCalendarBrand::PLAN_STORIES;
    }

    protected function inferStartYear(string $text): int
    {
        // Prefer an explicit date range like "23 Dec 2026" or "Dec 2026"
        if (preg_match('/\b(?:jan|feb|mar|apr|may|jun|jul|aug|sep|sept|oct|nov|dec)[a-z]*\s+(20\d{2})\b/i', $text, $m)) {
            return (int) $m[1];
        }
        if (preg_match('/\b(202\d|203\d)\b/', $text, $m)) {
            return (int) $m[1];
        }

        return (int) Carbon::now('Asia/Qatar')->year;
    }

    protected function normalizeText(string $raw): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $raw);
        $text = str_replace(["\u{00A0}", "\u{200B}", "\u{FEFF}"], ' ', $text);
        $text = str_replace(["\u{2018}", "\u{2019}"], "'", $text);
        $text = str_replace(["\u{201C}", "\u{201D}"], '"', $text);
        $text = str_replace(["\u{2013}", "\u{2014}"], '-', $text);

        // Strip standalone page number lines like "Page 3 of 18" or "— 3 —"
        $lines = explode("\n", $text);
        $cleaned = [];
        foreach ($lines as $line) {
            $trimmed = trim(preg_replace('/[ \t]+/', ' ', $line) ?? $line);
            if (preg_match('/^(?:page\s+\d+(?:\s*(?:of|\/)\s*\d+)?|\d+\s*\/\s*\d+|-\s*\d+\s*-)$/i', $trimmed)) {
                continue;
            }
            $cleaned[] = $trimmed;
        }

        return trim(implode("\n", $cleaned));
    }

    // =========================================================================
    // FORMAT 1 — LALEEN BEAUTY SALON 30-DAY 5-STORY PLAN
    // =========================================================================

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

        // Locate every Day N header (tolerant of PDF line wraps around date, theme, stack, DM)
        $pattern = '/(?:^|\n)\s*Day\s+(\d{1,2})\s*(?:\(\s*([^)\n]{3,24})\s*\)|[-:|]\s*(\d{1,2}\s+[A-Za-z]{3,9}(?:\s+\d{4})?|[A-Za-z]{3,9}\s+\d{1,2}(?:,?\s+\d{4})?))\s*(?:[-:|]\s*)?([^\n]*)/i';
        preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);

        $totalMatches = count($matches[0]);
        $prevDate = null;

        for ($i = 0; $i < $totalMatches; $i++) {
            $dayNum = (int) $matches[1][$i][0];
            $rawDate = trim((string) ($matches[2][$i][0] ?: $matches[3][$i][0]));
            $headerRest = trim((string) $matches[4][$i][0]);
            $blockStart = $matches[0][$i][1] + strlen($matches[0][$i][0]);
            $blockEnd = ($i + 1 < $totalMatches) ? $matches[0][$i + 1][1] : strlen($text);
            $blockBody = trim(substr($text, $blockStart, $blockEnd - $blockStart));

            if (isset($seenDayNumbers[$dayNum])) {
                $duplicatesSkipped++;
                continue;
            }
            $seenDayNumbers[$dayNum] = true;

            // Combine header line + any immediately wrapped Stack/DM line before S1
            $preSlotText = $headerRest;
            if (preg_match('/^(.*?)(?=(?:^|\n)\s*(?:S[1-5]\b|Story\s*[1-5]\b))/is', $blockBody, $preMatch)) {
                $extraHeader = trim($preMatch[1]);
                if ($extraHeader !== '') {
                    $preSlotText = trim($preSlotText . ' ' . preg_replace('/\s+/', ' ', $extraHeader));
                }
            }

            $stackCode = null;
            if (preg_match('/Stack\s*:\s*([0-9A-Za-z\s,+\/-]{2,40}?)(?=\s+DM\s*:|\s*$|\n)/i', $preSlotText, $sm)) {
                $stackCode = trim($sm[1]);
                $preSlotText = trim(str_replace($sm[0], '', $preSlotText));
            }

            $dmKeyword = null;
            if (preg_match('/DM\s*:\s*([A-Za-z0-9_\-\s]{1,32}?)(?=\s+Stack\s*:|\s*$|\n)/i', $preSlotText, $dm)) {
                $dmKeyword = strtoupper(trim($dm[1]));
                $preSlotText = trim(str_replace($dm[0], '', $preSlotText));
            }

            // Strip table column header noise if it got pulled into headerRest
            $theme = trim((string) preg_replace('/\b(?:Slot|Time|Template|Footage|On-Screen Copy|Copy|Review|Sticker)\b.*$/i', '', $preSlotText));
            $theme = trim($theme, " \t\n\r-:|");

            $scheduledDate = $this->resolveDateWithRollover($rawDate, $startYear, $prevDate, $dayNum);
            $stackTokens = $stackCode ? array_values(array_filter(preg_split('/[\s,|\/]+/', $stackCode) ?: [])) : [];

            $slots = $this->extractStorySlots($blockBody, 5, $defaults, $stackTokens, $dmKeyword, null);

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

        $itemsCount = array_sum(array_map(fn (array $d) => count($d['slots']), $days));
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

    // =========================================================================
    // FORMAT 3 — LALEEN RITUALS 30-DAY 4-STORY PLAN (WITH PHASE & DEDUP)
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

        // Detect Phase 1 / Phase 2 positions in document order
        $phasePositions = [];
        if (preg_match_all('/(?:^|\n)\s*(Phase\s*[12]\s*[:\-]\s*[^\n]+)/i', $text, $pMatches, PREG_OFFSET_CAPTURE)) {
            foreach ($pMatches[1] as $pm) {
                $phasePositions[] = [
                    'offset' => $pm[1],
                    'label' => trim(preg_replace('/\s+/', ' ', $pm[0]) ?? $pm[0]),
                ];
            }
        }

        // Match Day N + date in various formats:
        //   "Day 1 (28 Dec) - Theme", "Day 1 - 28 Dec - Theme", "Day 1 | 28 Dec | Theme",
        //   "Day 1\n28 Dec\nTheme", "Day 1 28 Dec - Theme"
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

            // Deduplication Rule: keep FIRST clean occurrence per Day N
            if (isset($seenDayNumbers[$dayNum])) {
                $duplicatesSkipped++;
                continue;
            }
            $seenDayNumbers[$dayNum] = true;

            // Resolve active Phase from document position or Day number fallback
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
            // If theme wrapped to the line right before Story 1 / S1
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
            $slots = $this->extractStorySlots($blockBody, 4, $defaults, [], $dmKeyword, $phase);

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

        $itemsCount = array_sum(array_map(fn (array $d) => count($d['slots']), $days));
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
     * Extract individual Story slots (S1–S5 or Story 1–Story 4) from a single Day block.
     *
     * @param  array<int, string>  $defaultTimes
     * @param  list<string>  $stackTokens
     * @return list<array<string, mixed>>
     */
    protected function extractStorySlots(
        string $blockBody,
        int $maxSlots,
        array $defaultTimes,
        array $stackTokens,
        ?string $dayDmKeyword,
        ?string $phase
    ): array {
        // Match slot markers like:
        //   "S1 11:30 AM ...", "S1 (11:30 AM) ...", "Story 1 (11:00 AM PKT) - 1Q (16s Paced): ..."
        //   "Story 1 — 11:00 AM | 1Q (16s Paced) ..."
        $slotPattern = '/(?:^|\n)\s*(?:S|Story\s*)([1-' . $maxSlots . '])\b\s*(?:\(?\s*(\d{1,2}:\d{2}\s*(?:AM|PM)(?:\s*(?:PKT|AST|QAT))?)\s*\)?)?\s*[-:|]?\s*/i';
        preg_match_all($slotPattern, $blockBody, $slotMatches, PREG_OFFSET_CAPTURE);

        $slotsByNumber = [];
        $count = count($slotMatches[0]);

        for ($j = 0; $j < $count; $j++) {
            $slotNum = (int) $slotMatches[1][$j][0];
            if ($slotNum < 1 || $slotNum > $maxSlots) {
                continue;
            }
            if (isset($slotsByNumber[$slotNum])) {
                continue;
            }

            $rawTime = trim((string) $slotMatches[2][$j][0]);
            $startPos = $slotMatches[0][$j][1] + strlen($slotMatches[0][$j][0]);
            $endPos = ($j + 1 < $count) ? $slotMatches[0][$j + 1][1] : strlen($blockBody);
            $slotBody = trim(substr($blockBody, $startPos, $endPos - $startPos));

            // Stop slot body cleanly if a Phase 2 header or section divider appears at the bottom of a day
            if (preg_match('/\n\s*(?:Phase\s*[12]\s*[:\-]|Part\s*\d+\s*[:\-])/i', $slotBody, $cut, PREG_OFFSET_CAPTURE)) {
                $slotBody = trim(substr($slotBody, 0, $cut[0][1]));
            }

            // If time appeared right at the start of slotBody on next line
            if ($rawTime === '' && preg_match('/^(\d{1,2}:\d{2}\s*(?:AM|PM)(?:\s*(?:PKT|AST|QAT))?)\s*[-:|]?\s*/i', $slotBody, $tm)) {
                $rawTime = trim($tm[1]);
                $slotBody = trim(substr($slotBody, strlen($tm[0])));
            }

            $scheduledTime = $rawTime !== ''
                ? preg_replace('/\s+/', ' ', strtoupper($rawTime))
                : ($defaultTimes[$slotNum] ?? null);

            // Extract Template Code + optional duration (e.g. "1Q (16s Paced)" or "1A" or "Template: 2B")
            $templateCode = null;
            if (preg_match('/^(?:Template\s*:\s*)?(\d[A-Z]{1,2}\s*\([^)\n]{2,28}\)|\d[A-Z]{1,2}\b)\s*[-:|]?\s*/i', $slotBody, $tcm)) {
                $templateCode = trim($tcm[1]);
                $slotBody = trim(substr($slotBody, strlen($tcm[0])));
            } elseif (preg_match('/Template\s*:\s*([^\n|]{2,36})/i', $slotBody, $tcm2)) {
                $templateCode = trim($tcm2[1]);
            } elseif (! empty($stackTokens[$slotNum - 1])) {
                $templateCode = $stackTokens[$slotNum - 1];
            }

            // Extract labeled subfields inside slot body
            $footage = $this->extractLabeledField($slotBody, ['Footage', 'Visual', 'Video', 'Clip', 'B-Roll', 'Shot']);
            $review = $this->extractLabeledField($slotBody, ['Verified 5★ Review', 'Verified 5* Review', '5★ Review', '5-Star Review', 'Review', 'Social Proof', 'Proof']);
            $sticker = $this->extractLabeledField($slotBody, ['Engagement Sticker', 'Sticker', 'Poll', 'Question Box', 'Slider', 'Price\/Offer', 'Offer & DM', 'Offer', 'CTA']);
            $explicitCopy = $this->extractLabeledField($slotBody, ['On-Screen Copy', 'On-Screen Text', 'Copy', 'Text', 'Caption', 'Script']);

            $slotDm = $dayDmKeyword;
            if (preg_match('/\bDM\s*[:"]?\s*([A-Z0-9_\-]{2,28})/i', $slotBody, $sdm)) {
                $slotDm = strtoupper(trim($sdm[1]));
            }

            // If no explicit "Copy:" label was present, clean leftover prose into on_screen_copy
            $onScreenCopy = $explicitCopy;
            if ($onScreenCopy === null) {
                $remainder = $slotBody;
                foreach ([$footage, $review, $sticker] as $already) {
                    if ($already !== null && $already !== '') {
                        $remainder = str_replace($already, '', $remainder);
                    }
                }
                $remainder = preg_replace('/\b(?:Footage|Visual|Video|Clip|B-Roll|Shot|Verified 5★ Review|Verified 5\* Review|5★ Review|Review|Social Proof|Proof|Engagement Sticker|Sticker|Poll|Question Box|Slider|Price\/Offer|Offer & DM|Offer|CTA)\s*:\s*/iu', '', $remainder) ?? $remainder;
                $remainder = trim(preg_replace('/\s+/', ' ', $remainder) ?? $remainder, " \t\n\r-|:");
                if ($remainder !== '') {
                    $onScreenCopy = $remainder;
                }
            }

            $slotsByNumber[$slotNum] = [
                'slot_number' => $slotNum,
                'scheduled_time' => $scheduledTime,
                'template_code' => $templateCode,
                'footage_notes' => $footage,
                'on_screen_copy' => $onScreenCopy,
                'review_or_proof' => $review,
                'sticker_or_cta' => $sticker,
                'dm_keyword' => $slotDm,
                'phase' => $phase,
            ];
        }

        ksort($slotsByNumber);

        return array_values($slotsByNumber);
    }

    // =========================================================================
    // FORMAT 2 & FORMAT 4 — 30-DAY REELS POSTING PLAN (SALON & RITUALS)
    // =========================================================================

    /**
     * @return array<string, mixed>
     */
    protected function parseReelsPlan(string $text, string $brand, int $startYear): array
    {
        $notes = [];
        $reels = [];
        $seenDayNumbers = [];
        $duplicatesSkipped = 0;

        // Split off Part 4: Locked Cover Schedule if present so cover rows don't collide with main Reel rows
        $mainText = $text;
        $coverSectionText = '';
        if (preg_match('/(?:^|\n)\s*(?:Part\s*4\b[^\n]*|Locked\s+Cover\s+Schedule[^\n]*|IG\s+Cover\s+Lockup\s+Schedule[^\n]*)/i', $text, $partMatch, PREG_OFFSET_CAPTURE)) {
            $splitPos = $partMatch[0][1];
            $mainText = trim(substr($text, 0, $splitPos));
            $coverSectionText = trim(substr($text, $splitPos));
        }

        // Match Reel rows: "D1 Fri, 25 Dec", "D1 (25 Dec)", "D1 25 Dec", "Day 1 (25 Dec)", "Day 1 - Fri, 25 Dec"
        $weekdayOpt = '(?:(?:Mon|Tue|Tues|Wed|Thu|Thur|Thurs|Fri|Sat|Sun)[a-z]*,?\s+)?';
        $dateFrag = '(?:\d{1,2}\s+(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*(?:\s+\d{4})?|(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*\s+\d{1,2}(?:,?\s+\d{4})?)';
        $reelPattern = '/(?:^|\n)\s*(?:D|Day\s*)(\d{1,2})\b\s*[-:|(\s]*(' . $weekdayOpt . $dateFrag . ')\)?\s*[-:|]?\s*([^\n]*)/i';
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

            $rawDate = trim((string) $matches[2][$i][0]);
            $firstLineRest = trim((string) $matches[3][$i][0]);
            $blockStart = $matches[0][$i][1] + strlen($matches[0][$i][0]);
            $blockEnd = ($i + 1 < $totalMatches) ? $matches[0][$i + 1][1] : strlen($mainText);
            $blockBody = trim(substr($mainText, $blockStart, $blockEnd - $blockStart));

            $scheduledDate = $this->resolveDateWithRollover($rawDate, $startYear, $prevDate, $dayNum);
            $fullBlock = trim($firstLineRest . "\n" . $blockBody);

            // Extract visual hook (V:) and text hook (T:)
            $hookVisual = $this->extractLabeledField($fullBlock, ['V', 'Visual Hook', '0-3s Visual', 'Visual']);
            $hookText = $this->extractLabeledField($fullBlock, ['T', 'Text Hook', 'On-Screen Text', '0-3s Text', 'Hook Text']);
            $assetFilename = $this->extractLabeledField($fullBlock, ['Asset', 'File', 'Video File', 'Clip']);
            $dmCta = $this->extractLabeledField($fullBlock, ['DM CTA', 'CTA', 'Call to Action']);
            $captionRaw = $this->extractLabeledField($fullBlock, ['Caption']);
            $branchScope = $this->extractLabeledField($fullBlock, ['Branch', 'Branches', 'Location', 'Scope']);

            if ($branchScope === null) {
                $branchScope = $this->detectBranchScopeInBlock($fullBlock, $brand);
            }

            // Extract hashtags cleanly from caption or block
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

            // Extract Pillar and Service/Topic from the opening header text (before V:, T:, Asset:, Caption:)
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

        // Attach Part 4: Locked Cover Schedule to matching Reel days
        $coversAttached = 0;
        if ($coverSectionText !== '' && ! empty($reels)) {
            $coversByDay = $this->parseCoverScheduleSection($coverSectionText);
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
     * Parse Part 4: Locked Cover Schedule rows (`D1 25 Dec ... Recommended Cover Image ... CATEGORY / Title`).
     *
     * @return array<int, array{cover_image_notes: ?string, cover_lockup_category: ?string, cover_lockup_title: ?string}>
     */
    protected function parseCoverScheduleSection(string $coverSectionText): array
    {
        $covers = [];
        $dateFrag = '(?:\d{1,2}\s+(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*|(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*\s+\d{1,2})';
        $pattern = '/(?:^|\n)\s*(?:D|Day\s*)(\d{1,2})\b\s*[-:|(\s]*(?:' . $dateFrag . ')?\)?\s*[-:|]?\s*([^\n]*)/i';
        preg_match_all($pattern, $coverSectionText, $matches, PREG_OFFSET_CAPTURE);

        $count = count($matches[0]);
        for ($i = 0; $i < $count; $i++) {
            $dayNum = (int) $matches[1][$i][0];
            if ($dayNum < 1 || $dayNum > 31 || isset($covers[$dayNum])) {
                continue;
            }
            $firstLine = trim((string) $matches[2][$i][0]);
            $startPos = $matches[0][$i][1] + strlen($matches[0][$i][0]);
            $endPos = ($i + 1 < $count) ? $matches[0][$i + 1][1] : strlen($coverSectionText);
            $rest = trim(substr($coverSectionText, $startPos, $endPos - $startPos));
            $chunk = trim(preg_replace('/\s+/', ' ', $firstLine . ' ' . $rest) ?? '');

            $coverNotes = null;
            $lockupCategory = null;
            $lockupTitle = null;

            // Check explicit labels first: "Cover Image: ... | Cover Lockup: TRANSFORMATION / Caramel Lob"
            $labeledImg = $this->extractLabeledField($firstLine . "\n" . $rest, ['Recommended Cover Image', 'Cover Image', 'Cover']);
            $labeledLockup = $this->extractLabeledField($firstLine . "\n" . $rest, ['Final IG Cover Lockup', 'IG Cover Lockup', 'Cover Lockup', 'Lockup']);

            if ($labeledLockup !== null) {
                [$lockupCategory, $lockupTitle] = $this->splitLockup($labeledLockup);
                $coverNotes = $labeledImg;
            } elseif (preg_match('/\b([A-Z][A-Z0-9 &+\-]{2,26})\s*\/\s*([^|\n]{2,90})$/', $chunk, $lm)) {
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
     * @return array{0: ?string, 1: ?string}
     */
    protected function splitLockup(string $raw): array
    {
        $clean = trim($raw);
        if ($clean === '') {
            return [null, null];
        }

        if (preg_match('/^([^\/|]+?)\s*[\/|]\s*(.+)$/', $clean, $m)) {
            return [trim($m[1]), trim($m[2])];
        }

        return [null, $clean];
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

        // Handle "Transformation | Caramel Lob Balayage" or "Paid Ad Hero - Hair Treatment" or "[Transformation] Caramel Lob"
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
            'Verified 5★ Review', 'Verified 5\* Review', '5★ Review', '5-Star Review', 'Review', 'Social Proof', 'Proof',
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

        // Also match inline labels like "Footage: ... Copy: wrapped text..." across PDF line wraps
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

            // Rollover across year boundary (e.g., Dec 31 -> Jan 1)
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
        $dates = array_values(array_filter(array_map(fn (array $item) => $item['scheduled_date'] ?? null, $items)));
        if (empty($dates)) {
            return [null, null];
        }
        sort($dates);

        return [$dates[0], $dates[count($dates) - 1]];
    }
}
