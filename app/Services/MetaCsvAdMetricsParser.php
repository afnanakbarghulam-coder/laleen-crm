<?php

namespace App\Services;

use App\Models\AdCampaignMetric;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Deterministic, BOM-safe, currency-aware parser for standard Meta Ads Manager
 * Campaign Export CSV files (27 columns). Zero AI/OCR latency or error.
 */
class MetaCsvAdMetricsParser
{
    public const DEFAULT_USD_TO_QAR = 3.64;

    /**
     * Map normalized (lowercased, currency-suffix-stripped) Meta CSV headers to canonical field names.
     */
    private const HEADER_ALIASES = [
        'reporting starts' => 'reporting_starts',
        'reporting start' => 'reporting_starts',
        'reporting ends' => 'reporting_ends',
        'reporting end' => 'reporting_ends',
        'campaign name' => 'campaign_name',
        'campaign delivery' => 'delivery_status',
        'delivery' => 'delivery_status',
        'attribution setting' => 'attribution_setting',
        'results' => 'results_count',
        'result indicator' => 'result_indicator',
        'reach' => 'reach',
        'frequency' => 'frequency',
        'cost per results' => 'cost_per_result',
        'cost per result' => 'cost_per_result',
        'ad set budget' => 'ad_set_budget',
        'ad set budget type' => 'ad_set_budget_type',
        'amount spent' => 'amount_spent',
        'ends' => 'ends_at_label',
        'impressions' => 'impressions',
        'cpm (cost per 1,000 impressions)' => 'cpm',
        'cpm (cost per 1000 impressions)' => 'cpm',
        'cpm' => 'cpm',
        'link clicks' => 'link_clicks',
        'shop_clicks' => 'shop_clicks',
        'shop clicks' => 'shop_clicks',
        'cpc (cost per link click)' => 'cpc',
        'cpc (link)' => 'cpc',
        'ctr (link click-through rate)' => 'ctr',
        'ctr (link)' => 'ctr',
        'clicks (all)' => 'clicks_all',
        'ctr (all)' => 'ctr_all',
        'cpc (all)' => 'cpc_all',
        'landing page views' => 'landing_page_views',
        'cost per landing page view' => 'cost_per_lpv',
        'results (initial)' => 'results_initial',
        'results (initial) indicator' => 'results_initial_indicator',
    ];

    /**
     * Parse an uploaded Meta Ads Manager CSV file into normalized snapshot metadata and campaign rows.
     *
     * @return array{
     *     currency: string,
     *     period_start: ?string,
     *     period_end: ?string,
     *     period_label: ?string,
     *     campaigns: list<array<string, mixed>>,
     *     active_count: int,
     *     total_count: int,
     *     headers_detected: list<string>
     * }
     *
     * @throws ValidationException
     */
    public function parseUploadedFile(UploadedFile $file): array
    {
        $realPath = $file->getRealPath();
        if (!$realPath || !is_readable($realPath)) {
            throw ValidationException::withMessages([
                'csv_file' => 'The uploaded CSV file could not be read. Please export again from Meta Ads Manager.',
            ]);
        }

        $raw = file_get_contents($realPath);
        if ($raw === false || trim($raw) === '') {
            throw ValidationException::withMessages([
                'csv_file' => 'The uploaded CSV file is empty.',
            ]);
        }

        // Guard against binary files renamed to .csv / .txt (e.g. PNG, JPEG, PDF, XLSX/ZIP)
        if ($this->looksLikeBinaryFile($raw)) {
            throw ValidationException::withMessages([
                'csv_file' => 'This file does not appear to be a valid text CSV export. Please upload a Meta Ads Manager .csv file.',
            ]);
        }

        return $this->parseCsvString($raw);
    }

    /**
     * Parse raw Meta CSV text (UTF-8 / UTF-16 BOM-safe, RFC-4180 quoted values).
     *
     * @return array{
     *     currency: string,
     *     period_start: ?string,
     *     period_end: ?string,
     *     period_label: ?string,
     *     campaigns: list<array<string, mixed>>,
     *     active_count: int,
     *     total_count: int,
     *     headers_detected: list<string>
     * }
     *
     * @throws ValidationException
     */
    public function parseCsvString(string $raw): array
    {
        $normalizedText = $this->normalizeEncodingAndNewlines($raw);
        if (trim($normalizedText) === '') {
            throw ValidationException::withMessages([
                'csv_file' => 'The uploaded CSV file contains no data.',
            ]);
        }

        $delimiter = $this->detectDelimiter($normalizedText);
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $normalizedText);
        rewind($stream);

        $headerRow = null;
        while (($row = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            if ($this->isBlankRow($row)) {
                continue;
            }
            $headerRow = $row;
            break;
        }

        if ($headerRow === null || count($headerRow) < 3) {
            fclose($stream);

            throw ValidationException::withMessages([
                'csv_file' => 'Missing required Meta Ads Manager CSV header row. Ensure the export includes Campaign name, Amount spent, and Impressions.',
            ]);
        }

        $columnMap = [];
        $headersDetected = [];
        $detectedCurrency = null;
        $amountSpentCurrency = null;

        foreach ($headerRow as $idx => $rawHeader) {
            $cleanHeader = $this->cleanHeaderCell((string) $rawHeader);
            if ($cleanHeader === '') {
                continue;
            }
            $headersDetected[] = $cleanHeader;

            [$baseKey, $headerCurrency] = $this->parseHeaderAndCurrency($cleanHeader);
            $canonical = self::HEADER_ALIASES[$baseKey] ?? null;

            if ($canonical !== null && !array_key_exists($canonical, $columnMap)) {
                $columnMap[$canonical] = $idx;
            }

            if ($headerCurrency !== null) {
                if ($canonical === 'amount_spent') {
                    $amountSpentCurrency = $headerCurrency;
                } elseif ($detectedCurrency === null) {
                    $detectedCurrency = $headerCurrency;
                }
            }
        }

        $missingRequired = [];
        if (!isset($columnMap['campaign_name'])) {
            $missingRequired[] = 'Campaign name';
        }
        if (!isset($columnMap['amount_spent'])) {
            $missingRequired[] = 'Amount spent';
        }
        if (!isset($columnMap['impressions'])) {
            $missingRequired[] = 'Impressions';
        }

        if ($missingRequired !== []) {
            fclose($stream);

            throw ValidationException::withMessages([
                'csv_file' => 'Invalid Meta Ads Manager CSV: missing required column(s): ' . implode(', ', $missingRequired) . '.',
            ]);
        }

        $currency = $amountSpentCurrency ?? $detectedCurrency ?? 'USD';

        $periodStarts = [];
        $periodEnds = [];
        $campaignsByKey = [];
        $orderedKeys = [];

        while (($row = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            if ($this->isBlankRow($row)) {
                continue;
            }

            $rawStart = $this->cellValue($row, $columnMap, 'reporting_starts');
            $rawEnd = $this->cellValue($row, $columnMap, 'reporting_ends');
            $parsedStart = $this->parseIsoDate($rawStart);
            $parsedEnd = $this->parseIsoDate($rawEnd);

            if ($parsedStart !== null) {
                $periodStarts[] = $parsedStart;
            }
            if ($parsedEnd !== null) {
                $periodEnds[] = $parsedEnd;
            }

            $rawCampaignName = $this->cellValue($row, $columnMap, 'campaign_name');
            $campaignName = AdCampaignMetric::cleanCampaignName((string) ($rawCampaignName ?? ''));

            // Skip blank campaign rows and Meta footer summary rows ("Total results", "Results from X campaigns")
            if ($campaignName === '' || AdCampaignMetric::isSummaryTotalRow($campaignName)) {
                continue;
            }

            $normalizedKey = AdCampaignMetric::normalizeCampaignKey($campaignName);

            $deliveryStatus = $this->parseDeliveryStatus($this->cellValue($row, $columnMap, 'delivery_status'));
            $attributionSetting = $this->parseCleanText($this->cellValue($row, $columnMap, 'attribution_setting'));
            $resultIndicator = $this->parseCleanText($this->cellValue($row, $columnMap, 'result_indicator'));
            $initialResultIndicator = $this->parseCleanText($this->cellValue($row, $columnMap, 'results_initial_indicator'));
            $budgetType = $this->parseBudgetType($this->cellValue($row, $columnMap, 'ad_set_budget_type'));
            $budget = $this->parseAdSetBudget($this->cellValue($row, $columnMap, 'ad_set_budget'), $budgetType);
            $endsLabel = $this->parseEndsLabel($this->cellValue($row, $columnMap, 'ends_at_label'));

            $parsedRow = [
                'campaign_name' => $campaignName,
                'date_from' => $parsedStart,
                'date_to' => $parsedEnd,
                'delivery_status' => $deliveryStatus,
                'attribution_setting' => $attributionSetting,
                'results_count' => AdCampaignMetric::sanitizeMetricValue('results_count', $this->cellValue($row, $columnMap, 'results_count')),
                'result_indicator' => $resultIndicator,
                'reach' => AdCampaignMetric::sanitizeMetricValue('reach', $this->cellValue($row, $columnMap, 'reach')),
                'frequency' => AdCampaignMetric::sanitizeMetricValue('frequency', $this->cellValue($row, $columnMap, 'frequency')),
                'cost_per_result' => AdCampaignMetric::sanitizeMetricValue('cost_per_result', $this->cellValue($row, $columnMap, 'cost_per_result')),
                'ad_set_budget' => $budget,
                'ad_set_budget_type' => $budgetType,
                'amount_spent' => AdCampaignMetric::sanitizeMetricValue('amount_spent', $this->cellValue($row, $columnMap, 'amount_spent')),
                'ends_at_label' => $endsLabel,
                'impressions' => AdCampaignMetric::sanitizeMetricValue('impressions', $this->cellValue($row, $columnMap, 'impressions')),
                'cpm' => AdCampaignMetric::sanitizeMetricValue('cpm', $this->cellValue($row, $columnMap, 'cpm')),
                'link_clicks' => AdCampaignMetric::sanitizeMetricValue('link_clicks', $this->cellValue($row, $columnMap, 'link_clicks')),
                'shop_clicks' => AdCampaignMetric::sanitizeMetricValue('shop_clicks', $this->cellValue($row, $columnMap, 'shop_clicks')),
                'cpc' => AdCampaignMetric::sanitizeMetricValue('cpc', $this->cellValue($row, $columnMap, 'cpc')),
                'ctr' => AdCampaignMetric::sanitizeMetricValue('ctr', $this->cellValue($row, $columnMap, 'ctr')),
                'clicks_all' => AdCampaignMetric::sanitizeMetricValue('clicks_all', $this->cellValue($row, $columnMap, 'clicks_all')),
                'ctr_all' => AdCampaignMetric::sanitizeMetricValue('ctr_all', $this->cellValue($row, $columnMap, 'ctr_all')),
                'cpc_all' => AdCampaignMetric::sanitizeMetricValue('cpc_all', $this->cellValue($row, $columnMap, 'cpc_all')),
                'landing_page_views' => AdCampaignMetric::sanitizeMetricValue('landing_page_views', $this->cellValue($row, $columnMap, 'landing_page_views')),
                'cost_per_lpv' => AdCampaignMetric::sanitizeMetricValue('cost_per_lpv', $this->cellValue($row, $columnMap, 'cost_per_lpv')),
                'results_initial' => AdCampaignMetric::sanitizeMetricValue('results_initial', $this->cellValue($row, $columnMap, 'results_initial')),
                'results_initial_indicator' => $initialResultIndicator,
            ];

            if (!isset($campaignsByKey[$normalizedKey])) {
                $campaignsByKey[$normalizedKey] = $parsedRow;
                $orderedKeys[] = $normalizedKey;
            } else {
                $campaignsByKey[$normalizedKey] = $this->mergeDuplicateCampaignRows($campaignsByKey[$normalizedKey], $parsedRow);
            }
        }

        fclose($stream);

        if ($orderedKeys === []) {
            throw ValidationException::withMessages([
                'csv_file' => 'No valid campaign rows were found in the uploaded CSV file.',
            ]);
        }

        $periodStart = $periodStarts !== [] ? min($periodStarts) : null;
        $periodEnd = $periodEnds !== [] ? max($periodEnds) : null;
        $periodLabel = ($periodStart && $periodEnd)
            ? (Carbon::parse($periodStart)->format('d M Y') . ' – ' . Carbon::parse($periodEnd)->format('d M Y'))
            : null;

        $campaigns = [];
        $activeCount = 0;
        foreach ($orderedKeys as $k) {
            $item = $campaignsByKey[$k];
            if ($periodStart !== null && $item['date_from'] === null) {
                $item['date_from'] = $periodStart;
            }
            if ($periodEnd !== null && $item['date_to'] === null) {
                $item['date_to'] = $periodEnd;
            }

            if (
                strtolower((string) ($item['delivery_status'] ?? '')) === 'active'
                || (float) ($item['amount_spent'] ?? 0) > 0
                || (int) ($item['impressions'] ?? 0) > 0
            ) {
                $activeCount++;
            }

            $campaigns[] = $item;
        }

        return [
            'currency' => $currency,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'period_label' => $periodLabel,
            'campaigns' => $campaigns,
            'active_count' => $activeCount,
            'total_count' => count($campaigns),
            'headers_detected' => $headersDetected,
        ];
    }

    private function looksLikeBinaryFile(string $raw): bool
    {
        // Reject PNG, JPEG, GIF, PDF, ZIP/XLSX signatures or NUL bytes (unless UTF-16 BOM)
        $hasUtf16Bom = str_starts_with($raw, "\xFF\xFE") || str_starts_with($raw, "\xFE\xFF");
        if ($hasUtf16Bom) {
            return false;
        }

        $prefix = substr($raw, 0, 8);
        if (
            str_starts_with($prefix, "\x89PNG")
            || str_starts_with($prefix, "\xFF\xD8\xFF")
            || str_starts_with($prefix, '%PDF-')
            || str_starts_with($prefix, "PK\x03\x04")
            || str_starts_with($prefix, 'GIF8')
        ) {
            return true;
        }

        return str_contains(substr($raw, 0, 2048), "\x00");
    }

    private function normalizeEncodingAndNewlines(string $raw): string
    {
        // Handle UTF-16LE / UTF-16BE BOM exports (Excel Unicode Text)
        if (str_starts_with($raw, "\xFF\xFE")) {
            $raw = (string) mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($raw, "\xFE\xFF")) {
            $raw = (string) mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
        }

        // Strip UTF-8 BOM (one or more just in case)
        $raw = (string) preg_replace('/^(?:\xEF\xBB\xBF)+/', '', $raw);

        // Normalize CRLF / CR to LF
        return str_replace(["\r\n", "\r"], "\n", $raw);
    }

    private function detectDelimiter(string $text): string
    {
        $firstLine = strtok($text, "\n") ?: '';
        $commaCount = substr_count($firstLine, ',');
        $semiCount = substr_count($firstLine, ';');
        $tabCount = substr_count($firstLine, "\t");

        if ($commaCount >= 2) {
            return ',';
        }
        if ($semiCount > $commaCount && $semiCount >= 2) {
            return ';';
        }
        if ($tabCount > $commaCount && $tabCount >= 2) {
            return "\t";
        }

        return ',';
    }

    private function isBlankRow(array $row): bool
    {
        foreach ($row as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    private function cleanHeaderCell(string $header): string
    {
        $header = (string) preg_replace('/^(?:\xEF\xBB\xBF)+/', '', $header);
        $header = str_replace("\u{00A0}", ' ', $header);

        return trim((string) preg_replace('/\s+/u', ' ', $header));
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private function parseHeaderAndCurrency(string $header): array
    {
        $lower = strtolower($header);
        $currency = null;

        if (preg_match('/^(.*?)\s*\(([a-z]{3})\)\s*$/i', $lower, $m)) {
            $candidate = strtoupper($m[2]);
            if (in_array($candidate, ['USD', 'QAR', 'AED', 'SAR', 'PKR', 'EUR', 'GBP', 'KWD', 'BHD', 'OMR'], true)) {
                $lower = trim($m[1]);
                $currency = $candidate;
            }
        }

        return [$lower, $currency];
    }

    private function cellValue(array $row, array $columnMap, string $canonical): ?string
    {
        if (!isset($columnMap[$canonical])) {
            return null;
        }

        $idx = $columnMap[$canonical];

        return array_key_exists($idx, $row) ? (string) $row[$idx] : null;
    }

    private function parseIsoDate(?string $raw): ?string
    {
        $str = trim((string) ($raw ?? ''));
        if ($str === '' || in_array(strtolower($str), ['-', '--', '—', '–', 'n/a', 'null', 'none', '0'], true)) {
            return null;
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $str, $m)) {
            if ($m[1] === '1970-01-01') {
                return null;
            }

            return $m[1];
        }

        try {
            $parsed = Carbon::parse($str);
            if ($parsed->year <= 1970) {
                return null;
            }

            return $parsed->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function parseCleanText(?string $raw): ?string
    {
        $str = trim((string) ($raw ?? ''));
        if ($str === '' || in_array(mb_strtolower($str, 'UTF-8'), ['-', '--', '—', '–', 'n/a', 'na', 'null', 'none'], true)) {
            return null;
        }

        return $str;
    }

    private function parseDeliveryStatus(?string $raw): ?string
    {
        $str = $this->parseCleanText($raw);

        return $str !== null ? strtolower($str) : null;
    }

    private function parseBudgetType(?string $raw): ?string
    {
        $str = $this->parseCleanText($raw);
        if ($str === null) {
            return null;
        }

        if (is_numeric($str) && (float) $str <= 0) {
            return null;
        }

        return ucfirst(strtolower($str));
    }

    private function parseAdSetBudget(?string $raw, ?string $budgetType): ?string
    {
        $str = $this->parseCleanText($raw);
        if ($str === null) {
            return null;
        }

        $stripped = str_replace(['$', '€', '£', ',', ' '], '', $str);
        if (is_numeric($stripped)) {
            $num = (float) $stripped;
            if ($num <= 0 && $budgetType === null) {
                return null;
            }

            return abs($num - round($num)) < 0.0001
                ? (string) ((int) round($num))
                : number_format($num, 2, '.', '');
        }

        return $str;
    }

    private function parseEndsLabel(?string $raw): ?string
    {
        $str = $this->parseCleanText($raw);
        if ($str === null) {
            return null;
        }

        if ($str === '0' || str_contains($str, '1970-01-01') || preg_match('/^0?1[\/\-]0?1[\/\-]1970/', $str)) {
            return null;
        }

        if (strtolower($str) === 'ongoing') {
            return 'Ongoing';
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $str, $m)) {
            try {
                return Carbon::parse($m[1])->format('d M Y');
            } catch (\Throwable) {
                return $m[1];
            }
        }

        return $str;
    }

    /**
     * Safely combine duplicate rows sharing the same campaign name inside a single CSV export.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private function mergeDuplicateCampaignRows(array $base, array $incoming): array
    {
        $sumCols = [
            'amount_spent', 'impressions', 'reach', 'results_count', 'link_clicks',
            'shop_clicks', 'clicks_all', 'landing_page_views', 'results_initial',
        ];

        foreach ($sumCols as $col) {
            if ($incoming[$col] !== null) {
                $base[$col] = ($base[$col] ?? 0) + $incoming[$col];
            }
        }

        $fillIfNull = [
            'delivery_status', 'attribution_setting', 'result_indicator',
            'ad_set_budget', 'ad_set_budget_type', 'ends_at_label',
            'results_initial_indicator', 'frequency', 'cpm', 'cpc', 'ctr',
            'ctr_all', 'cpc_all', 'cost_per_result', 'cost_per_lpv',
        ];
        foreach ($fillIfNull as $col) {
            if ($base[$col] === null && $incoming[$col] !== null) {
                $base[$col] = $incoming[$col];
            }
        }

        return $base;
    }
}
