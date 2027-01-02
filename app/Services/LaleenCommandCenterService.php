<?php

namespace App\Services;

use App\Http\Controllers\LeadController;
use App\Models\AdLeadEntry;
use App\Models\Appointment;
use App\Models\ClientPackage;
use App\Models\Combo;
use App\Models\Customer;
use App\Models\EaManagementThread;
use App\Models\EcommerceExpense;
use App\Models\EcommerceProduct;
use App\Models\EcommerceSale;
use App\Models\Expense;
use App\Models\KpiMonthlyAd;
use App\Models\KpiStaffEvaluation;
use App\Models\Lead;
use App\Models\LegalTask;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\SocialContentPlan;
use App\Models\Staff;
use App\Models\StaffComplaint;
use App\Models\StaffNotice;
use App\Models\User;
use App\Services\Ea\CrmOperationalBible;
use App\Services\Ea\EaAutonomousFollowUpService;
use App\Services\Ea\EaChatThreadService;
use App\Services\Ea\EaExecutiveMemoryService;
use App\Services\Ea\EaLiveCrmReadService;
use App\Services\Ea\EaManagementThreadCreator;
use App\Services\Ea\EaRosterAndKpiTelemetryService;
use App\Services\Ea\GeminiLiveVoiceService;
use App\Services\OpsAuditService;
use App\Support\ClientMaintenancePlanner;
use App\Support\ContentCalendarBrand;
use App\Support\StaffSalesAnalytics;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Command Center Assistant Service (Text-Chat).
 *
 * All reporting queries are strictly read-only, with one safe Owner-authorized
 * write action (`create_ea_management_thread`) for opening tracked deliverables
 * inside the CRM `EA Management` Inbox (`ea_management_threads`).
 * Strictly excludes staff salaries, contract compensation, and PIN codes from all contexts.
 */
class LaleenCommandCenterService
{
    public const GEMINI_CONNECT_TIMEOUT_SECONDS = 15;

    public const GEMINI_DEEP_TIMEOUT_SECONDS = 90;

    public const GEMINI_CONVERSATIONAL_TIMEOUT_SECONDS = 45;

    public const GEMINI_TRANSIENT_MAX_RETRIES = 1;

    public const GEMINI_RETRY_BACKOFF_MICROSECONDS = 1500000;

    public const TOOL_LABELS = [
        'read_revenue_and_bookings' => 'Revenue & Bookings',
        'read_leads_and_money_brief' => 'Leads & Follow-Ups',
        'read_ops_actions' => 'EA Management Inbox',
        'create_ea_management_thread' => 'Open EA Management Thread',
        'update_ea_thread' => 'Update Existing EA Thread',
        'read_retention_radar' => 'Retention Radar',
        'read_staff_upsells_and_evaluations' => 'Staff Upsells & Evaluations',
        'read_branch_complaints_and_evals' => 'Branch Complaints (48h SLA) & Weekly Evals',
        'read_team_roster_and_kpis' => 'Live Team Roster & Role KPIs',
        'read_marketing_and_ads_pulse' => 'Marketing & Ads Pulse',
        'read_social_leads' => 'Social Leads & Conversions',
        'read_ad_leads' => 'Date-Scoped Ad Leads',
        'read_bookings_and_calendar' => 'Bookings & Calendar Drill-Down',
        'read_branch_stock' => 'Branch Stock Alerts',
        'read_shift_schedules' => 'Branch Shift Schedules',
        'read_legal_tasks' => 'Legal & Compliance Tasks',
        'read_finance_and_eod' => 'Finance, Expenses & Blind EOD Close',
        'read_ad_campaign_metrics' => 'Imported Meta Ad Campaign Metrics',
        'read_daily_attendance_and_upsells' => 'Daily Attendance, Upsells & Notices',
        'read_offers_and_services' => 'Active Offers, Services, Combos & Freebies',
        'read_retention_and_cancellations' => 'Retention, Cancellations & Freebie Credits',
        'read_rituals_ecommerce' => 'Laleen Rituals Ecommerce & Abandoned Carts',
        'read_content_schedule' => '7-Day Content Schedule & Covers',
        'read_lead_queue_details' => 'Individual Lead Queue & Lost Reasons',
        'read_expiring_documents' => 'Expiring Staff & Legal Compliance Docs',
        'read_historical_kpis_and_qa' => 'Historical Monthly KPIs & QA Fail Reasons',
        'lookup_client_or_staff' => 'Client & Staff Directory',
        'read_calendar_gaps_and_idle_capacity' => 'Chair-Gap & Idle Capacity',
        'read_unrecovered_cancellations' => 'Unrecovered Cancellations',
        'draft_whatsapp_closer_pitch' => 'WhatsApp Closer Draft',
        'read_full_crm_catalog_inventory_finance_and_ecommerce' => 'Finance, Catalog, Inventory & Ecommerce',
    ];

    /**
     * Sensitive staff payroll, contract compensation, and PIN keys that must NEVER enter
     * any LLM prompt, tool response, or telemetry payload.
     *
     * @var list<string>
     */
    private const SENSITIVE_PRIVACY_KEYS = [
        'base_salary',
        'hourly_wage',
        'commission_rate',
        'housing_allowance',
        'transport_allowance',
        'other_allowance',
        'salary',
        'salaries',
        'wage',
        'wages',
        'compensation',
        'compensation_amount',
        'contract_pin',
        'pin',
        'pin_code',
        'pin_hash',
        'staff_contract',
        'staff_contracts',
        'clauses',
        'clauses_body',
        'secure_token',
        'access_token',
        'signature_data',
    ];

    /**
     * Process a text and/or multimodal image chat message in locked Deep Analysis mode (zero voice/audio/TTS).
     *
     * @param  array<int, array<string, mixed>>  $imageAttachments
     */
    public function ask(
        string $prompt,
        string $mode = 'deep',
        array $history = [],
        ?User $actor = null,
        ?int $currentThreadId = null,
        array $imageAttachments = []
    ): array {
        // Lock Assistant Chat strictly to Deep Analysis mode (legacy 'fast' / 'deep_analysis' values normalize to 'deep')
        $mode = 'deep';
        $cleanPrompt = trim($prompt);
        if ($cleanPrompt === '' && ! empty($imageAttachments)) {
            $cleanPrompt = EaChatThreadService::DEFAULT_IMAGE_PROMPT;
        }

        $configuredModel = trim((string) config(
            'services.gemini.thinking_model',
            config('services.gemini.ea_brief_model', 'gemini-4-neon')
        ));
        $model = $configuredModel !== '' ? $configuredModel : 'gemini-4-neon';
        if (! app()->runningUnitTests() && $this->isRetiredGeminiModel($model)) {
            Log::info('Command Center replaced retired Gemini thinking_model with gemini-4-neon.', [
                'configured_model' => $model,
                'replacement_model' => 'gemini-4-neon',
            ]);
            $model = 'gemini-4-neon';
        }

        if ($this->isRestrictedPrivacyQuery($cleanPrompt)) {
            return [
                'ok' => true,
                'reply' => 'I keep staff salaries, contract compensation, and PIN codes strictly confidential so they are never surfaced here. I can pull staff upsells, weekly evaluations, bookings, leads, or pending ops actions for you right now instead.',
                'mode' => $mode,
                'model' => $model,
                'ai_live' => false,
                'privacy_blocked' => true,
                'tools_used' => [],
                'tool_badges' => [],
                'whatsapp_action' => null,
            ];
        }

        if (empty($imageAttachments) && $this->isStrayConfirmationAfterExecutedWrite($cleanPrompt, $history)) {
            $callerFirst = GeminiLiveVoiceService::resolveCallerIdentity($actor)['first_name'] ?? 'Afnan';
            $lastAssistant = $this->getLastAssistantMessageFromHistory($history);
            $loggedRef = '';
            if (preg_match('/(?:EA\s+(?:Management\s+)?Inbox\s+)?Thread\s*#(\d+)/i', $lastAssistant, $tm)) {
                $loggedRef = ' (**EA Inbox Thread #' . $tm[1] . '**)';
            }

            return [
                'ok' => true,
                'reply' => "That previous EA Management Inbox thread{$loggedRef} is already logged, {$callerFirst} — nothing was sent again. What would you like me to draft or send next?",
                'mode' => $mode,
                'model' => $model,
                'ai_live' => true,
                'ai_failed' => false,
                'retryable' => false,
                'diagnostic_error' => null,
                'tools_used' => [],
                'tool_badges' => [],
                'whatsapp_action' => null,
            ];
        }

        $telemetry = $this->scrubSensitiveStaffData($this->getLiveTelemetrySnapshot());
        $toolsUsed = [];
        $preloadedToolContext = $this->scrubSensitiveStaffData(
            $this->preloadRelevantToolsForPrompt($cleanPrompt, $toolsUsed, $telemetry)
        );

        $apiKey = trim((string) (config('services.gemini.api_key') ?: config('services.gemini.key')));
        $replyText = '';
        $aiLive = false;
        $resolvedModel = $model;
        $diagnosticError = null;

        if ($apiKey !== '') {
            try {
                $replyText = $this->runGeminiConversationLoop(
                    apiKey: $apiKey,
                    model: $model,
                    mode: $mode,
                    prompt: $cleanPrompt,
                    history: $history,
                    telemetry: $telemetry,
                    preloadedToolContext: $preloadedToolContext,
                    toolsUsed: $toolsUsed,
                    actor: $actor,
                    currentThreadId: $currentThreadId,
                    imageAttachments: $imageAttachments,
                    resolvedModel: $resolvedModel,
                    diagnosticError: $diagnosticError
                );
                if (trim($replyText) !== '') {
                    $aiLive = true;
                }
            } catch (\Throwable $e) {
                $diagnosticError = 'Error: ' . class_basename($e) . ' — ' . \Illuminate\Support\Str::limit($e->getMessage(), 120);
                Log::error('Command Center Gemini Deep Analysis request threw an unhandled exception; using live CRM summary fallback.', [
                    'model' => $model,
                    'mode' => $mode,
                    'images_count' => count($imageAttachments),
                    'exception' => $e::class,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if (trim($replyText) === '') {
            $replyText = $this->buildStructuredFallbackReply($cleanPrompt, $telemetry, $preloadedToolContext, $toolsUsed, $imageAttachments);
        }

        $whatsappAction = $preloadedToolContext['whatsapp_pitch'] ?? null;
        if (
            $whatsappAction === null
            && (
                in_array('draft_whatsapp_closer_pitch', $toolsUsed, true)
                || preg_match('/(?:whatsapp|closer\s+pitch|closer\s+script|draft.*(?:message|pitch|text)|write.*(?:whatsapp|pitch|message))/i', $cleanPrompt)
            )
        ) {
            try {
                $targetClient = $this->extractWhatsappTargetFromPrompt($cleanPrompt);
                $whatsappAction = $this->scrubSensitiveStaffData($this->draft_whatsapp_closer_pitch($targetClient));
                $toolsUsed[] = 'draft_whatsapp_closer_pitch';
            } catch (\Throwable) {
                $whatsappAction = null;
            }
        }

        $uniqueTools = array_values(array_unique($toolsUsed));
        $toolBadges = array_map(fn (string $name) => [
            'name' => $name,
            'label' => self::TOOL_LABELS[$name] ?? $name,
        ], $uniqueTools);

        $aiFailed = ($apiKey !== '' && ! $aiLive);

        return [
            'ok' => true,
            'reply' => $replyText,
            'mode' => $mode,
            'model' => $resolvedModel,
            'ai_live' => $aiLive,
            'ai_failed' => $aiFailed,
            'retryable' => $aiFailed,
            'diagnostic_error' => $aiFailed ? ($diagnosticError ?: 'Error: Gemini failed after retry') : null,
            'tools_used' => $uniqueTools,
            'tool_badges' => $toolBadges,
            'whatsapp_action' => $whatsappAction,
            'telemetry' => $telemetry,
        ];
    }

    /**
     * Backward-compatible alias for ask() (text-only, locked to Deep Analysis).
     */
    public function askFriday(
        string $prompt,
        string $mode = 'deep',
        string $voiceProfile = 'default',
        array $history = [],
        ?string $audioBase64 = null,
        ?string $audioMime = null,
        bool $skipTts = true
    ): array {
        return $this->ask($prompt, 'deep', $history);
    }

    /**
     * Detect deprecated/retired Gemini model IDs that return 404 or are superseded in production.
     */
    public function isRetiredGeminiModel(string $model): bool
    {
        $normalized = strtolower(trim($model));
        if ($normalized === '') {
            return true;
        }

        return (bool) preg_match(
            '/^(?:gemini-1\.5-|gemini-2\.0-|gemini-2\.5-pro\b|gemini-2\.5-flash-lite\b|gemini-4-argon\b)/i',
            $normalized
        );
    }

    /**
     * Detect pure conversational greetings / casual check-ins with zero operational query intent
     * so Deep Analysis replies warmly and naturally instead of dumping an unrequested audit report.
     */
    public function isPureConversationalGreeting(string $prompt): bool
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $prompt));
        if ($clean === '' || mb_strlen($clean) > 70) {
            return false;
        }

        // Any operational / business keyword means this is NOT a pure greeting
        if (preg_match('/\b(brief|summary|status|update|report|revenue|cash|sale|sales|booking|bookings|lead|leads|overdue|ops|task|kpi|kpis|branch|airport|wakrah|rituals|staff|stylist|upsell|complaint|eval|evaluation|stock|shift|legal|shaukat|laden|ahana|rhea|ayan|minal|zoya|areeba|ad|ads|cpl|roas|offer|offers|service|combo|finance|eod|profit|expense|retention|vip|cancel|content|reel|story|script|hook|audit|compare|priority|priorities|help\s+with|check)\b/i', $clean)) {
            return false;
        }

        $stripped = trim((string) preg_replace('/[!?.,~]+$/u', '', strtolower($clean)));

        return (bool) preg_match(
            '/^(?:(?:hi|hey|hello|heya|yo|hola|salam|assalam(?:u)?\s*alaikum|good\s+(?:morning|afternoon|evening|night))(?:\s+(?:there|nika|laleen|laleen\s+ea|ea|chief))?(?:[\s,!.-]+(?:how\s+are\s+you(?:\s+doing)?|how(?:\'s|\s+is)\s+it\s+going|how\s+are\s+things|what(?:\'s|\s+is)\s+up|hope\s+you(?:\'re|\s+are)\s+(?:good|well|doing\s+well)))?|how\s+are\s+you(?:\s+doing)?(?:\s+(?:today|nika|laleen))?|how(?:\'s|\s+is)\s+it\s+going|how\s+are\s+things|what(?:\'s|\s+is)\s+up|thanks?(?:\s+you)?(?:\s+(?:so\s+much|nika|laleen))?|thank\s+you(?:\s+(?:so\s+much|nika|laleen))?|nice\s+to\s+meet\s+you|you\s+there|are\s+you\s+there|test|testing)$/i',
            $stripped
        );
    }

    /**
     * Detect direct prompts requesting confidential salary, wage, contract compensation, or PIN data.
     */
    public function isRestrictedPrivacyQuery(string $prompt): bool
    {
        $q = strtolower(trim($prompt));
        if ($q === '') {
            return false;
        }

        return (bool) preg_match(
            '/\b(base_salary|hourly_wage|contract_pin|pin\s*code|pin\s*number|staff\s*pin|contract\s*pin|salary|salaries|wages?|payroll\s+rate|compensation)\b/i',
            $q
        );
    }

    /**
     * Recursively strip any sensitive salary, wage, contract compensation, or PIN keys from context payloads.
     */
    public function scrubSensitiveStaffData(array $payload): array
    {
        $clean = [];
        foreach ($payload as $key => $value) {
            if (is_string($key)) {
                $normalizedKey = strtolower(trim($key));
                if (in_array($normalizedKey, self::SENSITIVE_PRIVACY_KEYS, true)) {
                    continue;
                }
            }

            if (is_array($value)) {
                $clean[$key] = $this->scrubSensitiveStaffData($value);
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    /**
     * Build the live read-only telemetry snapshot (cached for 30s with safe cache wrappers).
     */
    public function getLiveTelemetrySnapshot(): array
    {
        $stateFingerprint = null;

        try {
            $opsCount = Schema::hasTable('ea_management_threads') ? EaManagementThread::production()->count() : 0;
            $stateFingerprint = implode('_', [
                'v3',
                Sale::count(),
                Appointment::count(),
                Lead::count(),
                Customer::count(),
                AdLeadEntry::count(),
                Expense::count(),
                Product::count(),
                Service::count(),
                Combo::count(),
                StaffComplaint::count(),
                EcommerceSale::count(),
                $opsCount,
            ]);

            if ($this->safeCacheGet('cc_live_telemetry_fingerprint') !== $stateFingerprint) {
                $this->safeCacheForget('cc_live_telemetry_snapshot');
            }

            $cached = $this->safeCacheGet('cc_live_telemetry_snapshot');
            if (is_array($cached) && empty($cached['_is_fallback'])) {
                return $this->scrubSensitiveStaffData($cached);
            }
        } catch (\Throwable $e) {
            Log::warning('Command Center telemetry fingerprint check failed.', [
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);
            $this->safeCacheForget('cc_live_telemetry_snapshot');
            $this->safeCacheForget('cc_live_telemetry_fingerprint');

            return $this->fallbackTelemetrySnapshot();
        }

        $snapshot = $this->buildLiveTelemetrySnapshot();

        if ($stateFingerprint !== null && empty($snapshot['_is_fallback'])) {
            $this->safeCachePut('cc_live_telemetry_fingerprint', $stateFingerprint, 30);
            $this->safeCachePut('cc_live_telemetry_snapshot', $snapshot, 30);
        }

        unset($snapshot['_is_fallback']);

        return $this->scrubSensitiveStaffData($snapshot);
    }

    public function buildLiveTelemetrySnapshot(): array
    {
        try {
            $revenue = $this->read_revenue_and_bookings('all', 'today');
            $leads = $this->read_leads_and_money_brief();
            $opsActions = $this->read_ops_actions();
            $retention = $this->read_retention_radar();
            $staff = $this->read_staff_upsells_and_evaluations('all');
            $marketing = $this->read_marketing_and_ads_pulse();
            $calendarGaps = $this->read_calendar_gaps_and_idle_capacity('all');
            $unrecovered = $this->read_unrecovered_cancellations(14);
            $crmOperations = $this->read_full_crm_catalog_inventory_finance_and_ecommerce('all');
            $nowQatar = now(OpsAuditService::TIMEZONE);
            $opHours = OpsAuditService::operatingHoursContext($nowQatar);
            $operationalModules = app(EaLiveCrmReadService::class)->buildCompactOperationalDigest($nowQatar);

            return $this->scrubSensitiveStaffData([
                'generated_at' => $nowQatar->format('d M Y, H:i') . ' AST',
                'operating_hours' => $opHours,
                'revenue' => $revenue,
                'leads' => $leads,
                'ops_actions' => $opsActions,
                'retention' => $retention,
                'staff' => $staff,
                'marketing' => $marketing,
                'calendar_gaps' => $calendarGaps,
                'unrecovered_cancellations' => $unrecovered,
                'crm_operations' => $crmOperations,
                'operational_modules' => $operationalModules,
            ]);
        } catch (\Throwable $e) {
            Log::error('Command Center telemetry snapshot failed.', [
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);
            $this->safeCacheForget('cc_live_telemetry_snapshot');
            $this->safeCacheForget('cc_live_telemetry_fingerprint');

            return $this->fallbackTelemetrySnapshot() + ['_is_fallback' => true];
        }
    }

    private function fallbackTelemetrySnapshot(): array
    {
        return [
            'generated_at' => now(OpsAuditService::TIMEZONE)->format('d M Y, H:i') . ' AST',
            'revenue' => ['today_total_net_qar' => 0, 'mtd_total_net_qar' => 0, 'branches' => []],
            'leads' => ['overdue_count' => 0, 'due_today_count' => 0, 'top_three_potential_qar' => 0, 'top_money_leads' => [], 'top_five_leads' => []],
            'ops_actions' => ['open_count' => 0, 'overdue_count' => 0, 'urgent_count' => 0, 'top_pending_items' => []],
            'retention' => ['due_for_refill_count' => 0, 'package_renewal_count' => 0, 'bleeding_vips_count' => 0, 'total_actionable_clients' => 0],
            'staff' => ['prorated_target_qar' => 0, 'top_stylists' => [], 'open_complaints_count' => 0],
            'marketing' => ['ad_leads_total' => 0, 'ad_conversion_pct' => 0, 'attributed_ad_revenue_qar' => 0, 'reels_posted' => 0, 'reels_target' => 4, 'stories_posted' => 0, 'stories_target' => 7],
            'calendar_gaps' => ['total_booked_today' => 0, 'total_idle_capacity_qar' => 0, 'branches' => []],
            'unrecovered_cancellations' => ['unrecovered_count' => 0, 'trapped_revenue_qar' => 0, 'top_unrecovered_clients' => []],
            'crm_operations' => [
                'finance' => ['today_expenses_qar' => 0, 'mtd_expenses_qar' => 0, 'mtd_net_profit_qar' => 0, 'expenses_by_category' => []],
                'services' => ['total_services_count' => 0, 'categories_count' => 0, 'combos_count' => 0, 'top_booked_services_mtd' => []],
                'products' => ['total_products_count' => 0, 'out_of_stock_count' => 0, 'low_stock_count' => 0, 'low_stock_items' => [], 'top_selling_products' => []],
                'ecommerce' => ['total_products_count' => 0, 'total_orders_count' => 0, 'total_revenue_qar' => 0, 'total_expenses_qar' => 0, 'top_ecommerce_products' => []],
            ],
        ];
    }

    private function safeCacheGet(string $key, mixed $default = null): mixed
    {
        try {
            return Cache::get($key, $default);
        } catch (\Throwable) {
            return $default;
        }
    }

    private function safeCachePut(string $key, mixed $value, int $seconds): void
    {
        try {
            Cache::put($key, $value, $seconds);
        } catch (\Throwable) {
            // Ignore cache store failures so Command Center never throws a 500
        }
    }

    private function safeCacheForget(string $key): void
    {
        try {
            Cache::forget($key);
        } catch (\Throwable) {
            // Ignore cache store failures so Command Center never throws a 500
        }
    }

    /**
     * Execute any of the EA Command Center tools by name.
     * Wrapped in a protective try/catch so a single module query error never crashes the entire chat turn.
     */
    public function executeTool(string $toolName, array $args = []): array
    {
        try {
            $raw = match ($toolName) {
                'read_revenue_and_bookings' => $this->read_revenue_and_bookings(
                    (string) ($args['branch'] ?? 'all'),
                    (string) ($args['period'] ?? 'today')
                ),
                'read_leads_and_money_brief' => $this->read_leads_and_money_brief(),
                'read_ops_actions' => $this->read_ops_actions(),
                'create_ea_management_thread' => $this->create_ea_management_thread(
                    (string) ($args['staff_name'] ?? ($args['owner'] ?? ($args['assigned_to'] ?? ''))),
                    (string) ($args['title'] ?? ''),
                    (string) ($args['directive'] ?? ($args['notes'] ?? '')),
                    (string) ($args['deadline'] ?? ''),
                    (string) ($args['category'] ?? 'ops_task'),
                    (string) ($args['priority'] ?? 'high'),
                    ! empty($args['no_deadline'])
                        || ! array_key_exists('deadline', $args)
                        || trim((string) ($args['deadline'] ?? '')) === ''
                ),
                'update_ea_thread' => app(EaManagementThreadCreator::class)->updateThread(
                    threadId: isset($args['thread_id']) && is_numeric($args['thread_id']) ? (int) $args['thread_id'] : null,
                    instructions: (string) ($args['instructions'] ?? ($args['directive'] ?? ($args['notes'] ?? ''))),
                    staffName: isset($args['staff_name']) ? (string) $args['staff_name'] : null,
                    title: isset($args['title']) ? (string) $args['title'] : null,
                    deadlineRaw: (string) ($args['deadline'] ?? ''),
                    priorityRaw: isset($args['priority']) ? (string) $args['priority'] : null,
                    sourceLabel: 'CRM Assistant Chat',
                    modelUsed: 'crm-chat:update_ea_thread',
                    allowOwnerRecipient: true,
                    actor: auth()->user() instanceof User ? auth()->user() : null
                ),
                'read_retention_radar' => $this->read_retention_radar(),
                'read_staff_upsells_and_evaluations' => $this->read_staff_upsells_and_evaluations(
                    (string) ($args['branch'] ?? 'all')
                ),
                'read_branch_complaints_and_evals' => app(EaLiveCrmReadService::class)->readBranchComplaintsAndEvals(
                    (string) ($args['branch'] ?? 'all')
                ),
                'read_team_roster_and_kpis' => $this->read_team_roster_and_kpis(
                    isset($args['staff_name']) ? (string) $args['staff_name'] : null,
                    isset($args['month']) ? (string) $args['month'] : null
                ),
                'read_marketing_and_ads_pulse' => $this->read_marketing_and_ads_pulse(),
                'read_social_leads' => app(EaLiveCrmReadService::class)->readSocialLeads(
                    period: (string) ($args['period'] ?? 'month'),
                    staffName: isset($args['staff_name']) ? (string) $args['staff_name'] : null,
                    platform: isset($args['platform']) ? (string) $args['platform'] : null
                ),
                'read_ad_leads' => app(EaLiveCrmReadService::class)->readAdLeadsByRange(
                    range: (string) ($args['range'] ?? 'today'),
                    branch: (string) ($args['branch'] ?? 'all')
                ),
                'read_bookings_and_calendar' => app(EaLiveCrmReadService::class)->readBookingsAndCalendar(
                    date: isset($args['date']) ? (string) $args['date'] : 'today',
                    branch: (string) ($args['branch'] ?? 'all'),
                    stylistName: isset($args['stylist_name']) ? (string) $args['stylist_name'] : null
                ),
                'read_branch_stock' => app(EaLiveCrmReadService::class)->readBranchStock(
                    branch: (string) ($args['branch'] ?? 'all'),
                    category: isset($args['category']) ? (string) $args['category'] : null
                ),
                'read_shift_schedules' => app(EaLiveCrmReadService::class)->readShiftSchedules(
                    date: isset($args['date']) ? (string) $args['date'] : 'today',
                    branch: (string) ($args['branch'] ?? 'all')
                ),
                'read_legal_tasks' => app(EaLiveCrmReadService::class)->readLegalTasks(
                    status: (string) ($args['status'] ?? 'open')
                ),
                'read_finance_and_eod' => app(EaLiveCrmReadService::class)->readFinanceAndEod(
                    branch: (string) ($args['branch'] ?? 'all'),
                    date: isset($args['date']) ? (string) $args['date'] : 'today'
                ),
                'read_ad_campaign_metrics' => app(EaLiveCrmReadService::class)->readAdCampaignMetrics(
                    workspace: (string) ($args['workspace'] ?? 'all'),
                    branch: (string) ($args['branch'] ?? 'all'),
                    region: (string) ($args['region'] ?? 'all')
                ),
                'read_daily_attendance_and_upsells' => app(EaLiveCrmReadService::class)->readDailyAttendanceAndUpsells(
                    date: isset($args['date']) ? (string) $args['date'] : 'today',
                    branch: (string) ($args['branch'] ?? 'all')
                ),
                'read_offers_and_services' => app(EaLiveCrmReadService::class)->readOffersAndServices(
                    query: isset($args['query']) ? (string) $args['query'] : null,
                    branch: (string) ($args['branch'] ?? 'all')
                ),
                'read_retention_and_cancellations' => app(EaLiveCrmReadService::class)->readRetentionAndCancellations(
                    cancellationDays: isset($args['cancellation_days']) ? (int) $args['cancellation_days'] : 14,
                    freebieWindowDays: isset($args['freebie_window_days']) ? (int) $args['freebie_window_days'] : 7
                ),
                'read_rituals_ecommerce' => app(EaLiveCrmReadService::class)->readRitualsEcommerce(
                    region: (string) ($args['region'] ?? 'all')
                ),
                'read_content_schedule' => app(EaLiveCrmReadService::class)->readContentSchedule(
                    days: isset($args['days']) ? (int) $args['days'] : 7,
                    brand: (string) ($args['brand'] ?? 'all')
                ),
                'read_lead_queue_details' => app(EaLiveCrmReadService::class)->readLeadQueueDetails(
                    bucket: (string) ($args['bucket'] ?? 'overdue'),
                    agentName: isset($args['agent_name']) ? (string) $args['agent_name'] : null
                ),
                'read_expiring_documents' => app(EaLiveCrmReadService::class)->readExpiringDocuments(
                    horizonDays: isset($args['horizon_days']) ? (int) $args['horizon_days'] : 60,
                    scope: (string) ($args['scope'] ?? 'all')
                ),
                'read_historical_kpis_and_qa' => app(EaLiveCrmReadService::class)->readHistoricalKpisAndQa(
                    staffName: isset($args['staff_name']) ? (string) $args['staff_name'] : null,
                    month: isset($args['month']) ? (string) $args['month'] : null,
                    comparePreviousMonth: isset($args['compare_previous_month'])
                        ? filter_var($args['compare_previous_month'], FILTER_VALIDATE_BOOLEAN)
                        : true
                ),
                'lookup_client_or_staff' => $this->lookup_client_or_staff(
                    (string) ($args['query'] ?? '')
                ),
                'read_calendar_gaps_and_idle_capacity' => $this->read_calendar_gaps_and_idle_capacity(
                    (string) ($args['branch'] ?? 'all'),
                    isset($args['date']) ? (string) $args['date'] : null
                ),
                'read_unrecovered_cancellations' => $this->read_unrecovered_cancellations(
                    isset($args['days']) ? (int) $args['days'] : 14
                ),
                'draft_whatsapp_closer_pitch' => $this->draft_whatsapp_closer_pitch(
                    (string) ($args['client_query'] ?? $args['query'] ?? 'top_lead'),
                    (string) ($args['angle'] ?? 'auto')
                ),
                'read_full_crm_catalog_inventory_finance_and_ecommerce' => $this->read_full_crm_catalog_inventory_finance_and_ecommerce(
                    (string) ($args['scope'] ?? 'all')
                ),
                default => ['ok' => false, 'error' => "Unknown Command Center tool: {$toolName}"],
            };
        } catch (\Throwable $e) {
            Log::error('Command Center EA tool execution threw an exception; returning structured error to Gemini.', [
                'tool' => $toolName,
                'args' => $this->scrubSensitiveStaffData($args),
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'tool' => $toolName,
                'error' => true,
                'exception' => class_basename($e),
                'message' => 'Temporarily unable to query ' . (self::TOOL_LABELS[$toolName] ?? $toolName) . ' (' . class_basename($e) . '). Acknowledge this gap honestly instead of guessing.',
            ];
        }

        return $this->scrubSensitiveStaffData($raw);
    }

    /**
     * PRIMARY ACCOUNTABILITY WRITE TOOL: Open a tracked deliverable/deadline thread directly inside
     * the staff member's CRM `EA Management` Inbox (`ea_management_threads`), retiring duplicate
     * legacy Ops Tracker creation for EA-managed deliverables.
     */
    public function create_ea_management_thread(
        string $staffName,
        string $title,
        string $directive = '',
        string $deadline = '',
        string $category = 'ops_task',
        string $priority = 'high',
        bool $noDeadline = false
    ): array {
        // Belt-and-suspenders Ownership & Chain-of-Command write guard (#13 / #14)
        $violation = $this->detectWrongOwnerOrHrWriteViolation(
            prompt: '',
            staffName: $staffName,
            title: $title,
            directive: $directive
        );
        if ($violation !== null) {
            return [
                'ok' => false,
                'requires_owner_confirmation' => true,
                'wrong_owner_or_hr_blocked' => true,
                'violation_type' => $violation['type'],
                'message' => $violation['tool_message'],
                'recommended_owners' => $violation['recommended_owners'],
            ];
        }

        $result = app(EaManagementThreadCreator::class)->create(
            staffName: $staffName,
            title: $title,
            directive: $directive,
            deadlineRaw: $noDeadline ? '' : $deadline,
            categoryRaw: $category,
            priorityRaw: $priority,
            sourceLabel: 'CRM Assistant Chat',
            modelUsed: 'crm-chat:create_ea_management_thread',
            allowNoDeadline: $noDeadline,
            allowOwnerRecipient: true,
            actor: auth()->user() instanceof User ? auth()->user() : null
        );

        if (! empty($result['ok'])) {
            $this->safeCacheForget('cc_live_telemetry_snapshot');
            $this->safeCacheForget('cc_live_telemetry_fingerprint');
        }

        return $result;
    }

    /**
     * Alias for executeTool().
     */
    public function executeToolCall(string $toolName, array $args = []): array
    {
        return $this->executeTool($toolName, $args);
    }

    /**
     * Alias for geminiFunctionDeclarations().
     */
    public function getToolDeclarations(): array
    {
        return $this->geminiFunctionDeclarations();
    }

    /**
     * TOOL 1: Read-Only Revenue & Bookings across Old Airport and Wakrah.
     */
    public function read_revenue_and_bookings(string $branch = 'all', string $period = 'today'): array
    {
        $branch = strtolower(trim($branch));
        $branches = in_array($branch, ['old_airport', 'wakrah'], true)
            ? [$branch]
            : ['old_airport', 'wakrah'];

        $todayStart = now()->startOfDay();
        $todayEnd = now()->endOfDay();
        $monthStart = now()->startOfMonth()->startOfDay();
        $monthEnd = now()->endOfMonth()->endOfDay();

        $branchStats = [];
        $totalTodayNet = 0.0;
        $totalMtdNet = 0.0;
        $totalTodayCompleted = 0;
        $totalTodayUpcoming = 0;
        $totalTodayCancelledOrNoShow = 0;
        $totalMtdCompleted = 0;

        foreach ($branches as $bKey) {
            $todaySales = Sale::query()
                ->where('branch', $bKey)
                ->whereBetween('created_at', [$todayStart, $todayEnd])
                ->get(['id', 'total_amount', 'tip_amount']);

            $todayNet = round((float) $todaySales->sum(fn (Sale $s) => max(0.0, (float) $s->total_amount - (float) $s->tip_amount)), 2);

            $mtdSales = Sale::query()
                ->where('branch', $bKey)
                ->whereBetween('created_at', [$monthStart, $monthEnd])
                ->get(['id', 'total_amount', 'tip_amount']);

            $mtdNet = round((float) $mtdSales->sum(fn (Sale $s) => max(0.0, (float) $s->total_amount - (float) $s->tip_amount)), 2);

            $mtdSaleIds = $mtdSales->pluck('id');
            $paymentSplit = [
                'cash' => $mtdSaleIds->isNotEmpty()
                    ? round((float) SalePayment::whereIn('sale_id', $mtdSaleIds)->where('method', 'cash')->sum('amount'), 2)
                    : 0.0,
                'card' => $mtdSaleIds->isNotEmpty()
                    ? round((float) SalePayment::whereIn('sale_id', $mtdSaleIds)->where('method', 'card')->sum('amount'), 2)
                    : 0.0,
                'online_transfer' => $mtdSaleIds->isNotEmpty()
                    ? round((float) SalePayment::whereIn('sale_id', $mtdSaleIds)->where('method', 'online_transfer')->sum('amount'), 2)
                    : 0.0,
            ];

            $todayAppts = Appointment::query()
                ->where('branch', $bKey)
                ->where(function ($q) use ($todayStart, $todayEnd) {
                    $q->whereBetween('appointment_datetime', [$todayStart, $todayEnd])
                        ->orWhere(function ($sub) use ($todayStart) {
                            $sub->whereNull('appointment_datetime')
                                ->whereDate('booking_date', $todayStart->toDateString());
                        });
                })
                ->get(['status', 'price']);

            $completedToday = $todayAppts->where('status', 'completed')->count();
            $upcomingToday = $todayAppts->whereIn('status', ['pending', 'confirmed', 'scheduled', 'arrived', 'in_progress'])->count();
            $cancelledOrNoShowToday = $todayAppts->whereIn('status', ['cancelled', 'no_show'])->count();
            $projectedOpenQarToday = round((float) $todayAppts->whereIn('status', ['pending', 'confirmed', 'scheduled', 'arrived', 'in_progress'])->sum('price'), 2);

            $mtdCompleted = Appointment::query()
                ->where('branch', $bKey)
                ->where('status', 'completed')
                ->whereBetween('appointment_datetime', [$monthStart, $monthEnd])
                ->count();

            $branchStats[$bKey] = [
                'branch_key' => $bKey,
                'branch_label' => $bKey === 'old_airport' ? 'Old Airport' : 'Wakrah',
                'today_net_qar' => $todayNet,
                'mtd_net_qar' => $mtdNet,
                'mtd_payment_split' => $paymentSplit,
                'today_completed_visits' => $completedToday,
                'today_upcoming_bookings' => $upcomingToday,
                'today_projected_open_qar' => $projectedOpenQarToday,
                'today_cancelled_or_no_show' => $cancelledOrNoShowToday,
                'mtd_completed_visits' => $mtdCompleted,
            ];

            $totalTodayNet += $todayNet;
            $totalMtdNet += $mtdNet;
            $totalTodayCompleted += $completedToday;
            $totalTodayUpcoming += $upcomingToday;
            $totalTodayCancelledOrNoShow += $cancelledOrNoShowToday;
            $totalMtdCompleted += $mtdCompleted;
        }

        return [
            'period_requested' => $period,
            'branch_requested' => $branch,
            'today_total_net_qar' => round($totalTodayNet, 2),
            'today_total_net_sales_ex_tips_qar' => round($totalTodayNet, 2),
            'mtd_total_net_qar' => round($totalMtdNet, 2),
            'mtd_total_net_sales_ex_tips_qar' => round($totalMtdNet, 2),
            'revenue_vs_profit_note' => 'These figures are NET SALES (revenue excluding tips) BEFORE branch expenses — NEVER quote them as Net Profit. Read true MTD Net Profit strictly from finance.mtd_net_profit_qar (Net Sales minus Expenses).',
            'today_completed_visits' => $totalTodayCompleted,
            'today_upcoming_bookings' => $totalTodayUpcoming,
            'today_cancelled_or_no_show' => $totalTodayCancelledOrNoShow,
            'mtd_completed_visits' => $totalMtdCompleted,
            'branches' => $branchStats,
        ];
    }

    /**
     * TOOL 2: Read-Only Leads Funnel & Morning Money Brief.
     */
    public function read_leads_and_money_brief(): array
    {
        /** @var LeadController $leadController */
        $leadController = app(LeadController::class);
        $brief = $leadController->buildMorningMoneyBrief();

        $monthStart = now()->startOfMonth()->startOfDay();
        $monthEnd = now()->endOfMonth()->endOfDay();

        $mtdLeads = Lead::query()
            ->with('agent:id,name')
            ->whereBetween('created_at', [$monthStart, $monthEnd])
            ->get(['id', 'assigned_agent_id', 'needful_done', 'category', 'service_interest', 'next_followup_date']);

        $mtdTotal = $mtdLeads->count();
        $mtdBooked = $mtdLeads->where('needful_done', 'booked')->count();
        $mtdConversionPct = $mtdTotal > 0 ? round(($mtdBooked / $mtdTotal) * 100, 1) : 0.0;

        $queueParity = app(EaAutonomousFollowUpService::class)->inspectChatTeamLeadQueue();
        $crmOverdueParity = (int) ($queueParity['crm_overdue'] ?? 0);
        $crmDueTodayParity = (int) ($queueParity['crm_due_today'] ?? 0);
        $unassignedTodayParity = (int) ($queueParity['unassigned_today'] ?? 0);
        $crmUnassignedParity = (int) ($queueParity['crm_unassigned'] ?? 0);
        $recentMetaAdsParity = (int) ($queueParity['recent_meta_ads_uncontacted'] ?? 0);

        $allOpenLeads = Lead::query()
            ->with('agent:id,name')
            ->where(function ($q) {
                $q->whereNull('needful_done')->orWhereNotIn('needful_done', Lead::CLOSED_STATUSES);
            })
            ->get(['id', 'assigned_agent_id', 'needful_done', 'next_followup_date']);

        $unassignedOpenCount = $crmUnassignedParity;
        $assignedOpenCount = $allOpenLeads->whereNotNull('assigned_agent_id')->count();

        $agentGroups = $mtdLeads->groupBy(fn (Lead $l) => $l->agent?->name ?: 'Unassigned');
        $agentLeaderboard = [];
        foreach ($agentGroups as $agentName => $rows) {
            $total = $rows->count();
            $booked = $rows->where('needful_done', 'booked')->count();
            $conv = $total > 0 ? round(($booked / $total) * 100, 1) : 0.0;
            $agentLeaderboard[] = [
                'agent' => $agentName,
                'total_leads' => $total,
                'booked_leads' => $booked,
                'conversion_pct' => $conv,
                'status' => $conv >= 30.0 ? 'PASS (>=30%)' : 'BELOW FLOOR (<30%)',
            ];
        }
        usort($agentLeaderboard, fn ($a, $b) => $b['booked_leads'] <=> $a['booked_leads']);

        $servicePriceMap = LeadController::buildServicePriceMap();
        $openTopLeads = Lead::query()
            ->with(['customer:id,name,phone', 'agent:id,name'])
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->where('phone', '!=', '-')
            ->where(function ($q) {
                $q->whereNull('needful_done')->orWhereNotIn('needful_done', Lead::CLOSED_STATUSES);
            })
            ->orderByRaw('CASE WHEN next_followup_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('next_followup_date')
            ->orderByDesc('id')
            ->limit(8)
            ->get()
            ->map(function (Lead $l) use ($servicePriceMap) {
                $services = is_array($l->service_interest) && count($l->service_interest)
                    ? implode(', ', $l->service_interest)
                    : ($l->category ? (Lead::CATEGORIES[$l->category] ?? $l->category) : 'Salon Service');
                $rawName = trim((string) ($l->customer?->name ?? ''));
                $name = ($rawName !== '' && !in_array(strtolower($rawName), ['guest', 'unnamed', 'unnamed client', '-', '—'], true))
                    ? $rawName
                    : (string) $l->phone;

                return [
                    'id' => $l->id,
                    'name' => $name,
                    'phone' => (string) $l->phone,
                    'assigned_agent' => $l->agent?->name ?: 'Unassigned',
                    'services' => $services,
                    'estimated_qar' => LeadController::estimateLeadQar($l, $servicePriceMap),
                    'notes' => trim((string) $l->customer_remarks),
                    'status' => (string) ($l->needful_done ?: 'open'),
                    'next_followup_date' => $l->next_followup_date ? $l->next_followup_date->toDateString() : null,
                ];
            })
            ->sortByDesc('estimated_qar')
            ->take(5)
            ->values()
            ->all();

        return [
            'crm_overdue' => $crmOverdueParity,
            'crm_due_today' => $crmDueTodayParity,
            'unassigned_today' => $unassignedTodayParity,
            'crm_unassigned' => $crmUnassignedParity,
            'recent_meta_ads_uncontacted' => $recentMetaAdsParity,
            'meta_ads_window_hours' => EaAutonomousFollowUpService::META_ADS_RECENT_WINDOW_HOURS,
            'queue_breakdown_text' => (string) ($queueParity['breakdown_text'] ?? ''),
            'due_today_count' => $crmDueTodayParity,
            'overdue_count' => $crmOverdueParity,
            'unscheduled_count' => (int) ($brief['unscheduled_count'] ?? 0),
            'open_leads_count' => (int) ($brief['open_leads_count'] ?? 0),
            'unassigned_open_leads_count' => $unassignedOpenCount,
            'assigned_open_leads_count' => $assignedOpenCount,
            'top_three_potential_qar' => (float) ($brief['top_three_potential_qar'] ?? 0),
            'top_money_leads' => $brief['top_money_leads'] ?? [],
            'top_five_leads' => $openTopLeads,
            'brief_text' => (string) ($brief['brief_text'] ?? ''),
            'mtd_total_leads' => $mtdTotal,
            'mtd_booked_leads' => $mtdBooked,
            'mtd_conversion_pct' => $mtdConversionPct,
            'conversion_target_pct' => 30.0,
            'conversion_verdict' => $mtdConversionPct >= 30.0 ? 'PASS' : 'NEEDS ATTENTION',
            'agent_leaderboard' => array_slice($agentLeaderboard, 0, 5),
            'agent_execution_summary' => [
                'total_open_leads' => $allOpenLeads->count(),
                'unassigned_open_leads_count' => $unassignedOpenCount,
                'assigned_open_leads_count' => $assignedOpenCount,
                'overdue_followups_count' => (int) ($brief['overdue_count'] ?? 0),
                'due_today_count' => (int) ($brief['due_today_count'] ?? 0),
                'mtd_total_leads' => $mtdTotal,
                'mtd_booked_leads' => $mtdBooked,
                'mtd_conversion_pct' => $mtdConversionPct,
                'agents_breakdown' => array_slice($agentLeaderboard, 0, 5),
            ],
        ];
    }

    /**
     * TOOL 2B: Read-Only Pending Accountability Items (`ea_management_threads`).
     */
    public function read_ops_actions(): array
    {
        try {
            if (!Schema::hasTable('ea_management_threads')) {
                return [
                    'open_count' => 0,
                    'overdue_count' => 0,
                    'urgent_count' => 0,
                    'top_pending_items' => [],
                ];
            }

            $nowQatar = now(OpsAuditService::TIMEZONE);
            $openThreads = EaManagementThread::query()
                ->production()
                ->where('status', '!=', EaManagementThread::STATUS_RESOLVED)
                ->with('staffUser:id,name')
                ->inboxOrdered()
                ->get();

            $overdueCount = $openThreads->filter(function (EaManagementThread $t) use ($nowQatar): bool {
                return $t->status === EaManagementThread::STATUS_ESCALATED
                    || ($t->due_at !== null && $t->due_at->copy()->timezone(OpsAuditService::TIMEZONE)->lte($nowQatar));
            })->count();

            $urgentCount = $openThreads->filter(fn (EaManagementThread $t) => $t->priority === EaManagementThread::PRIORITY_CRITICAL || $t->status === EaManagementThread::STATUS_ESCALATED)->count();

            $topPending = $openThreads->take(6)->map(function (EaManagementThread $t) use ($nowQatar) {
                $dueAt = $t->due_at ? $t->due_at->copy()->timezone(OpsAuditService::TIMEZONE) : null;
                $isOverdue = $t->status === EaManagementThread::STATUS_ESCALATED
                    || ($dueAt !== null && $dueAt->lte($nowQatar));
                $hoursRemaining = $dueAt ? (int) round($nowQatar->diffInMinutes($dueAt, false) / 60) : null;

                return [
                    'id' => (int) $t->id,
                    'title' => (string) $t->title,
                    'priority' => (string) ($t->priority ?: EaManagementThread::PRIORITY_NORMAL),
                    'status' => (string) $t->status,
                    'assigned_to' => $t->staffUser?->name ?: 'Unassigned',
                    'is_overdue' => $isOverdue,
                    'hours_remaining' => $hoursRemaining,
                    'due_at' => $dueAt ? $dueAt->format('d M Y, h:i A') . ' AST' : 'Unscheduled',
                ];
            })->values()->all();

            return [
                'open_count' => $openThreads->count(),
                'overdue_count' => $overdueCount,
                'urgent_count' => $urgentCount,
                'top_pending_items' => $topPending,
            ];
        } catch (\Throwable $e) {
            Log::warning('Command Center read_ops_actions fallback.', ['error' => $e->getMessage()]);

            return [
                'open_count' => 0,
                'overdue_count' => 0,
                'urgent_count' => 0,
                'top_pending_items' => [],
            ];
        }
    }

    /**
     * TOOL 3: Read-Only Retention Radar (Due for Refill, Packages Ending, Missing VIPs).
     */
    public function read_retention_radar(): array
    {
        $todayStart = now()->startOfDay();
        $cooldownCutoff = now()->subDays(Customer::RETENTION_COOLDOWN_DAYS);

        $allCustomers = Customer::query()->get(['id', 'name', 'phone', 'loyalty_points', 'last_retention_contacted_at']);
        $customerMap = $allCustomers->keyBy('id');

        $suppressedLookup = app(OutboundSuppressionService::class)->suppressedCustomerLookup();

        $completedStats = Appointment::query()
            ->whereNotNull('customer_id')
            ->where('status', 'completed')
            ->selectRaw('customer_id, COUNT(*) as completed_count, MAX(appointment_datetime) as last_visit, SUM(COALESCE(price, 0)) as price_sum')
            ->groupBy('customer_id')
            ->get()
            ->keyBy('customer_id');

        $salesLtv = Sale::query()
            ->whereNotNull('customer_id')
            ->get(['customer_id', 'services_total', 'products_total', 'packages_total', 'discount_amount'])
            ->groupBy('customer_id')
            ->map(fn ($sales) => round((float) $sales->sum(fn ($s) => max(0, (float) $s->services_total + (float) $s->products_total + (float) $s->packages_total - (float) $s->discount_amount)), 2));

        $dueQueue = (new ClientMaintenancePlanner())->dueQueue();
        $dueForRefillMap = [];
        $dueDetailsMap = [];

        foreach ($dueQueue as $row) {
            $cid = (int) $row->customer_id;
            if ($suppressedLookup->has($cid)) {
                continue;
            }

            $stat = $completedStats->get($cid);
            $completedCount = $stat ? (int) $stat->completed_count : (int) ($row->completed_visits_count ?? 1);
            $lastVisitAt = ($stat && $stat->last_visit) ? Carbon::parse($stat->last_visit) : null;
            $daysSinceLastVisit = $lastVisitAt
                ? (int) floor(($todayStart->timestamp - $lastVisitAt->copy()->startOfDay()->timestamp) / 86400)
                : (int) ($row->days_since_visit ?? 0);

            $hasExplicitInterval = (bool) ($row->has_explicit_interval ?? true);
            if (!$hasExplicitInterval && $daysSinceLastVisit >= 30) {
                continue;
            }

            $dueForRefillMap[$cid] = true;
            if (!isset($dueDetailsMap[$cid])) {
                $daysUntil = (int) $row->days_until;
                $dueDetailsMap[$cid] = [
                    'service_name' => $row->service_name,
                    'urgency' => $row->urgency,
                    'days_until' => $daysUntil,
                    'days_overdue' => $daysUntil < 0 ? abs($daysUntil) : 0,
                    'last_staff_name' => $row->last_staff_name ?? '',
                    'branch' => $row->branch ?? '',
                    'completed_visits_count' => $completedCount,
                ];
            }
        }

        $dueForRefill = collect(array_keys($dueForRefillMap))->values();
        $dueLookup = $dueForRefill->flip();

        $threeWeeksOut = now()->addDays(21)->endOfDay();
        $activePackages = ClientPackage::query()
            ->withCount(['services as redeemed_services_count' => fn ($q) => $q->where('status', 'redeemed')])
            ->where('status', 'active')
            ->where(function ($q) use ($todayStart) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>=', $todayStart);
            })
            ->where(function ($q) {
                $q->whereNotNull('sale_id')->orWhereNull('appointment_id');
            })
            ->get();

        $packageRenewal = $activePackages
            ->filter(function (ClientPackage $pkg) use ($threeWeeksOut) {
                $remaining = max(0, (int) $pkg->quantity_included - (int) $pkg->redeemed_services_count);
                return $remaining <= 1 || ($pkg->expires_at && $pkg->expires_at->lte($threeWeeksOut));
            })
            ->pluck('customer_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->reject(fn (int $id) => $suppressedLookup->has($id) || $dueLookup->has($id))
            ->values();
        $pkgLookup = $packageRenewal->flip();

        $silentClients = collect();
        $bleedingVips = collect();
        foreach ($completedStats as $cid => $stat) {
            $cid = (int) $cid;
            if ($suppressedLookup->has($cid) || $dueLookup->has($cid) || $pkgLookup->has($cid)) {
                continue;
            }

            $visits = (int) $stat->completed_count;
            $ltvVal = (float) ($salesLtv[$cid] ?? $stat->price_sum ?? 0);
            $lastVisitDate = $stat->last_visit ? Carbon::parse($stat->last_visit) : null;
            $daysSince = $lastVisitDate
                ? (int) floor(($todayStart->timestamp - $lastVisitDate->copy()->startOfDay()->timestamp) / 86400)
                : null;

            if ($daysSince !== null && $daysSince >= 30) {
                $silentClients->push($cid);
                if ($visits >= 2 || $ltvVal >= 500) {
                    $bleedingVips->push($cid);
                }
            }
        }

        $formatTopClients = function ($ids, string $bucket) use ($customerMap, $dueDetailsMap, $salesLtv, $completedStats) {
            return collect($ids)->take(5)->map(function (int $id) use ($customerMap, $dueDetailsMap, $salesLtv, $completedStats, $bucket) {
                $c = $customerMap->get($id);
                $detail = $dueDetailsMap[$id] ?? null;
                $ltv = (float) ($salesLtv[$id] ?? $completedStats->get($id)?->price_sum ?? 0);
                return [
                    'customer_id' => $id,
                    'name' => $c?->name ?? 'Client #' . $id,
                    'phone' => $c?->phone ?? '',
                    'ltv_qar' => round($ltv, 2),
                    'service' => $detail['service_name'] ?? 'Salon Service',
                    'days_overdue' => (int) ($detail['days_overdue'] ?? 0),
                    'bucket' => $bucket,
                ];
            })->values()->all();
        };

        return [
            'due_for_refill_count' => $dueForRefill->count(),
            'package_renewal_count' => $packageRenewal->count(),
            'silent_clients_count' => $silentClients->count(),
            'bleeding_vips_count' => $bleedingVips->count(),
            'total_actionable_clients' => $dueForRefill->count() + $packageRenewal->count() + $silentClients->count(),
            'due_for_refill_top' => $formatTopClients($dueForRefill, 'due_for_refill'),
            'package_renewal_top' => $formatTopClients($packageRenewal, 'package_renewal'),
            'silent_clients_top' => $formatTopClients($silentClients, 'silent_clients'),
            'bleeding_vips_top' => $formatTopClients($bleedingVips, 'bleeding_vips'),
        ];
    }

    /**
     * TOOL 4: Read-Only Staff Upsells & Weekly Evaluations (strictly zero salary/compensation/PIN fields).
     */
    public function read_staff_upsells_and_evaluations(string $branch = 'all'): array
    {
        $monthStart = now()->startOfMonth();
        $today = now();

        $analytics = new StaffSalesAnalytics($monthStart, $today, StaffSalesAnalytics::DEFAULT_MONTHLY_TARGET);
        $proratedTarget = $analytics->proratedTarget();
        $branchSummary = $analytics->branchComparison();

        $branchKey = strtolower(trim($branch));
        if (in_array($branchKey, ['old_airport', 'wakrah'], true)) {
            $staffRows = $analytics->computedStaff($branchKey)->sortByDesc('upsell')->values()->all();
        } else {
            $staffRows = $analytics->allStaffComputed()->sortByDesc('upsell')->values()->all();
        }

        $weekStart = now()->startOfWeek(Carbon::MONDAY)->toDateString();
        $weekEnd = now()->endOfWeek(Carbon::SUNDAY)->toDateString();

        $evalQuery = KpiStaffEvaluation::query()
            ->whereBetween('evaluation_date', [$weekStart, $weekEnd]);
        if (in_array($branchKey, ['old_airport', 'wakrah'], true)) {
            $evalQuery->where('branch', $branchKey);
        }
        $weekEvals = $evalQuery->get(['branch', 'overall_average']);
        $avgEvalScore = $weekEvals->isNotEmpty()
            ? round((float) $weekEvals->avg('overall_average'), 2)
            : null;

        $openComplaintsCount = StaffComplaint::query()
            ->whereNull('resolved_at')
            ->count();

        $mtdNoticesCount = StaffNotice::query()
            ->whereBetween('notice_date', [$monthStart->toDateString(), $today->toDateString()])
            ->count();

        $branchEvals = app(EaLiveCrmReadService::class)->readBranchEvaluationFindings($branchKey, 6);
        $branchComplaintsAndEvals = app(EaLiveCrmReadService::class)->readBranchComplaintsAndEvals($branchKey);

        return [
            'monthly_target_per_stylist_qar' => StaffSalesAnalytics::DEFAULT_MONTHLY_TARGET,
            'prorated_target_qar' => $proratedTarget,
            'green_floor_pct' => 85.0,
            'branch_summary' => $branchSummary,
            'top_stylists' => array_slice($staffRows, 0, 6),
            'bottom_stylists' => array_slice(array_reverse($staffRows), 0, 4),
            'current_week_evaluations_count' => $weekEvals->count(),
            'current_week_avg_score' => $avgEvalScore,
            'branch_evaluations' => $branchEvals['by_branch'] ?? [],
            'recent_branch_evaluations' => $branchEvals['recent_evaluations'] ?? [],
            'open_complaints_count' => $openComplaintsCount,
            'branch_complaints_by_branch' => $branchComplaintsAndEvals['branches'] ?? [],
            'oldest_open_complaints' => $branchComplaintsAndEvals['oldest_open_complaints'] ?? [],
            'mtd_notices_count' => $mtdNoticesCount,
            'active_team_roster' => app(EaRosterAndKpiTelemetryService::class)->compactRosterSnapshot(),
        ];
    }

    /**
     * TOOL 4B: Dynamic Live Team Roster & Structured Role KPIs (current or historical YYYY-MM).
     */
    public function read_team_roster_and_kpis(?string $staffName = null, ?string $month = null): array
    {
        return app(EaRosterAndKpiTelemetryService::class)->buildStaffKpiResponse($staffName, null, $month);
    }

    /**
     * TOOL 5: Read-Only Marketing, Monthly Ads & Weekly Content Pulse.
     */
    public function read_marketing_and_ads_pulse(): array
    {
        $now = now();
        $periodStart = $now->copy()->startOfMonth()->startOfDay();
        $periodEnd = $now->copy()->endOfDay();

        $adCols = ['id', 'branch', 'ticket_amount', 'category'];
        if (Schema::hasColumn('ad_lead_entries', 'status')) {
            $adCols[] = 'status';
        }
        if (Schema::hasColumn('ad_lead_entries', 'old_airport_amount')) {
            $adCols[] = 'old_airport_amount';
        }
        if (Schema::hasColumn('ad_lead_entries', 'wakrah_amount')) {
            $adCols[] = 'wakrah_amount';
        }

        $adLeads = AdLeadEntry::query()
            ->whereBetween('date', [$periodStart, $periodEnd])
            ->get($adCols);

        $totalAdLeads = $adLeads->count();
        $bookedAdLeadsCollection = $adLeads->filter(fn (AdLeadEntry $e) => $e->isBooked());
        $bookedAdLeads = $bookedAdLeadsCollection->count();
        $adConversionPct = $totalAdLeads > 0 ? round(($bookedAdLeads / $totalAdLeads) * 100, 1) : 0.0;
        $oaAdRevenueQar = round((float) $bookedAdLeadsCollection->sum(fn (AdLeadEntry $e) => $e->branchRevenue('old_airport')), 2);
        $wkAdRevenueQar = round((float) $bookedAdLeadsCollection->sum(fn (AdLeadEntry $e) => $e->branchRevenue('wakrah')), 2);
        $attributedRevenueQar = round((float) $bookedAdLeadsCollection->sum('ticket_amount'), 2);

        $adsByPhase = KpiMonthlyAd::query()
            ->where('plan_month', $now->format('Y-m'))
            ->selectRaw('phase, COUNT(*) as total, SUM(COALESCE(total_budget, 0)) as budget_sum')
            ->groupBy('phase')
            ->get()
            ->keyBy('phase')
            ->map(fn ($row) => [
                'count' => (int) $row->total,
                'budget_qar' => round((float) $row->budget_sum, 2),
            ])
            ->all();

        $weekStart = $now->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        $weekPlans = SocialContentPlan::query()
            ->where('week_start_date', $weekStart)
            ->get(['week_start_date', 'day_of_week', 'is_reel_posted', 'is_reel_skipped', 'are_stories_posted']);

        $reelsPosted = $weekPlans->filter(fn (SocialContentPlan $p) => $p->is_reel_posted && !$p->is_reel_skipped)->count();
        $storiesPosted = $weekPlans->where('are_stories_posted', true)->count();
        $reelTarget = SocialContentPlan::WEEKLY_REEL_TARGET;
        $storiesTarget = SocialContentPlan::WEEKLY_STORIES_TARGET;

        $daysElapsed = max(1, (int) $now->day);
        $completedDays = max(0, $daysElapsed - 1);
        $mtdStoriesTarget = $completedDays;
        $mtdReelsTarget = (int) floor(($completedDays * $reelTarget) / 7);
        $cumulativeMtdTarget = $mtdReelsTarget + $mtdStoriesTarget;

        $minDateStr = $periodStart->toDateString();
        $maxDateStr = $periodEnd->toDateString();
        $mtdPlans = SocialContentPlan::query()
            ->where('week_start_date', '>=', $periodStart->copy()->startOfWeek(Carbon::MONDAY)->toDateString())
            ->where('week_start_date', '<=', $periodEnd->copy()->startOfWeek(Carbon::MONDAY)->toDateString())
            ->get(['week_start_date', 'day_of_week', 'is_reel_posted', 'is_reel_skipped', 'are_stories_posted', 'reel_content', 'stories_content', 'reel_link'])
            ->filter(function (SocialContentPlan $p) use ($minDateStr, $maxDateStr): bool {
                $exactStr = $p->exactDate()->toDateString();

                return $exactStr >= $minDateStr && $exactStr <= $maxDateStr;
            })
            ->values();

        $mtdPublishedReels = $mtdPlans->filter(fn (SocialContentPlan $p) => $p->is_reel_posted && !$p->is_reel_skipped)->count();
        $mtdPublishedStories = $mtdPlans->where('are_stories_posted', true)->count();
        $mtdItemsCompleted = $mtdPublishedReels + $mtdPublishedStories;
        $hasMtdActivity = $mtdItemsCompleted > 0 || $mtdPlans->contains(
            fn (SocialContentPlan $p) => filled($p->reel_content) || filled($p->stories_content) || filled($p->reel_link)
        );

        if ($completedDays === 0) {
            $contentCompliancePct = $hasMtdActivity ? 100.0 : 0.0;
        } else {
            $credited = min($mtdPublishedReels, $mtdReelsTarget) + min($mtdPublishedStories, $mtdStoriesTarget);
            $contentCompliancePct = !$hasMtdActivity
                ? 0.0
                : ($cumulativeMtdTarget > 0 ? round(min(100.0, ($credited / $cumulativeMtdTarget) * 100), 1) : 100.0);
        }

        $opsAudit = app(OpsAuditService::class);
        $monthlyContentExecution = [
            ContentCalendarBrand::SALON => $opsAudit->auditBrandContentExecution(ContentCalendarBrand::SALON, $now),
            ContentCalendarBrand::RITUALS => $opsAudit->auditBrandContentExecution(ContentCalendarBrand::RITUALS, $now),
        ];

        $liveReader = app(EaLiveCrmReadService::class);
        $adLeadsLive = $liveReader->readAdLeadsByRange('today', 'all', $now);
        $socialLeadsLive = $liveReader->readSocialLeads('month', null, null, $now);

        return [
            'current_month' => $now->format('F Y'),
            'ad_leads_today' => $adLeadsLive['today'] ?? [],
            'ad_leads_14d' => $adLeadsLive['rolling_14d'] ?? [],
            'social_leads_summary' => $socialLeadsLive['periods'] ?? [],
            'ad_leads_total' => $totalAdLeads,
            'ad_leads_booked' => $bookedAdLeads,
            'ad_conversion_pct' => $adConversionPct,
            'ad_conversion_target_pct' => 20.0,
            'ad_conversion_verdict' => $adConversionPct >= 20.0 ? 'PASS (>=20%)' : 'BELOW FLOOR (<20%)',
            'attributed_ad_revenue_qar' => $attributedRevenueQar,
            'old_airport_ad_revenue_qar' => $oaAdRevenueQar,
            'wakrah_ad_revenue_qar' => $wkAdRevenueQar,
            'monthly_ads_by_phase' => $adsByPhase,
            'week_start_date' => $weekStart,
            'reels_posted' => $reelsPosted,
            'reels_target' => $reelTarget,
            'stories_posted' => $storiesPosted,
            'stories_target' => $storiesTarget,
            'mtd_items_completed' => $mtdItemsCompleted,
            'cumulative_mtd_target' => $cumulativeMtdTarget,
            'content_compliance_pct' => $contentCompliancePct,
            'monthly_content_execution' => $monthlyContentExecution,
        ];
    }

    /**
     * TOOL 6: Read-Only Client or Staff Directory Lookup.
     * Strictly selects non-confidential columns only (never base_salary, hourly_wage, contract_pin, or staff_contracts).
     */
    public function lookup_client_or_staff(string $query): array
    {
        $clean = trim($query);
        if ($clean === '') {
            return [
                'query' => '',
                'clients' => [],
                'staff' => [],
            ];
        }

        $customers = Customer::query()
            ->where(function ($q) use ($clean) {
                $q->where('name', 'like', "%{$clean}%")
                    ->orWhere('phone', 'like', "%{$clean}%");
            })
            ->limit(5)
            ->get(['id', 'name', 'phone', 'loyalty_points']);

        $customerSalesByCustomer = $customers->isEmpty()
            ? collect()
            : Sale::query()
                ->whereIn('customer_id', $customers->pluck('id'))
                ->get(['customer_id', 'services_total', 'products_total', 'packages_total', 'discount_amount', 'total_amount', 'tip_amount'])
                ->groupBy('customer_id');

        $clientResults = $customers->map(function (Customer $c) use ($customerSalesByCustomer) {
            $completedVisits = Appointment::query()
                ->where('customer_id', $c->id)
                ->where('status', 'completed')
                ->count();

            $lastVisit = Appointment::query()
                ->where('customer_id', $c->id)
                ->where('status', 'completed')
                ->max('appointment_datetime');

            $activePackages = ClientPackage::query()
                ->where('customer_id', $c->id)
                ->where('status', 'active')
                ->pluck('combo_name')
                ->values()
                ->all();

            $ltvQar = round((float) $customerSalesByCustomer->get($c->id, collect())
                ->sum(fn (Sale $sale) => AdLeadEntry::netSaleAmount($sale)), 2);

            return [
                'id' => $c->id,
                'name' => $c->name,
                'phone' => $c->phone,
                'completed_visits' => $completedVisits,
                'ltv_qar' => $ltvQar,
                'loyalty_points' => (int) $c->loyalty_points,
                'last_visit' => $lastVisit ? Carbon::parse($lastVisit)->format('d M Y') : null,
                'active_packages' => $activePackages,
            ];
        })->values()->all();

        $hasStaffRoleColumn = Schema::hasColumn('staff', 'role');
        $staffColumns = ['id', 'name', 'branch', 'employment_type'];
        if ($hasStaffRoleColumn) {
            $staffColumns[] = 'role';
        }

        $staffMatches = Staff::query()
            ->where(function ($q) use ($clean, $hasStaffRoleColumn) {
                $q->where('name', 'like', "%{$clean}%")
                    ->orWhere('branch', 'like', "%{$clean}%")
                    ->orWhere('employment_type', 'like', "%{$clean}%");
                if ($hasStaffRoleColumn) {
                    $q->orWhere('role', 'like', "%{$clean}%");
                }
            })
            ->limit(5)
            ->get($staffColumns);

        $analytics = new StaffSalesAnalytics(now()->startOfMonth(), now());
        $oaMap = $analytics->computedStaff('old_airport')->keyBy('staff_id');
        $wkMap = $analytics->computedStaff('wakrah')->keyBy('staff_id');

        $staffResults = $staffMatches->map(function (Staff $s) use ($oaMap, $wkMap, $hasStaffRoleColumn) {
            $row = $oaMap->get($s->id) ?? $wkMap->get($s->id);
            $roleValue = $hasStaffRoleColumn ? ($s->getAttribute('role') ?: $s->employment_type) : ($s->employment_type ?: 'Salon Team');

            return [
                'id' => $s->id,
                'name' => $s->name,
                'role' => $roleValue,
                'branch' => $s->branch,
                'mtd_upsell_qar' => (float) ($row['upsell'] ?? 0.0),
                'prorated_target_qar' => (float) ($row['prorated_target'] ?? 0.0),
                'target_pct' => (float) ($row['pct'] ?? 0.0),
            ];
        })->values()->all();

        return [
            'query' => $clean,
            'clients' => $clientResults,
            'staff' => $staffResults,
        ];
    }

    /**
     * TOOL 7: Read-Only Chair-Gap & Idle Stylist Capacity Detector across Old Airport and Wakrah (10:00–21:00).
     */
    public function read_calendar_gaps_and_idle_capacity(string $branch = 'all', ?string $date = null): array
    {
        $targetDate = ($date && trim($date) !== '')
            ? Carbon::parse($date)->toDateString()
            : now()->toDateString();

        $branchKey = strtolower(trim($branch));
        $branches = in_array($branchKey, ['old_airport', 'wakrah'], true)
            ? [$branchKey]
            : ['old_airport', 'wakrah'];

        $timeWindows = [
            '10:00–14:00' => [10, 14],
            '14:00–17:00' => [14, 17],
            '17:00–20:00' => [17, 20],
            '20:00–21:00' => [20, 21],
        ];

        $branchReport = [];
        $totalBookedToday = 0;
        $totalIdleCapacityQar = 0.0;

        foreach ($branches as $bKey) {
            $activeStylistCount = max(1, Staff::query()
                ->where('branch', $bKey)
                ->where('bookable', true)
                ->count());

            $appts = Appointment::query()
                ->where('branch', $bKey)
                ->whereNotIn('status', ['cancelled', 'no_show'])
                ->where(function ($q) use ($targetDate) {
                    $q->whereDate('booking_date', $targetDate)
                        ->orWhereDate('appointment_datetime', $targetDate);
                })
                ->get(['id', 'appointment_datetime', 'booking_date', 'staff_id', 'service_name', 'price']);

            $bookedCount = $appts->count();
            $totalBookedToday += $bookedCount;

            $totalChairSlotCapacity = $activeStylistCount * 6;
            $utilizationPct = round(min(100.0, ($bookedCount / max(1, $totalChairSlotCapacity)) * 100), 1);

            $openGapWindows = [];
            foreach ($timeWindows as $label => [$startHour, $endHour]) {
                $bookingsInWindow = $appts->filter(function (Appointment $a) use ($startHour, $endHour) {
                    if (!$a->appointment_datetime) {
                        return false;
                    }
                    $h = (int) Carbon::parse($a->appointment_datetime)->format('G');
                    return $h >= $startHour && $h < $endHour;
                })->count();

                $windowCapacity = $activeStylistCount * max(1, $endHour - $startHour - 1);
                if ($bookingsInWindow < $windowCapacity) {
                    $openGapWindows[] = $label;
                }
            }

            $idleSlots = max(0, $totalChairSlotCapacity - $bookedCount);
            $idleCapacityQar = round($idleSlots * 250.0, 2);
            $totalIdleCapacityQar += $idleCapacityQar;

            $branchReport[$bKey] = [
                'label' => $bKey === 'old_airport' ? 'Old Airport' : 'Wakrah',
                'booked_appointments_count' => $bookedCount,
                'active_stylists_count' => $activeStylistCount,
                'chair_utilization_pct' => $utilizationPct,
                'open_gap_windows' => array_slice($openGapWindows, 0, 3),
                'idle_slots_estimate' => $idleSlots,
                'idle_capacity_qar' => $idleCapacityQar,
            ];
        }

        $leadsBrief = $this->read_leads_and_money_brief();
        $topCallableLeads = array_slice($leadsBrief['top_money_leads'] ?? [], 0, 3);

        return [
            'date' => $targetDate,
            'operating_hours' => '10:00–21:00',
            'branches' => $branchReport,
            'total_booked_today' => $totalBookedToday,
            'total_idle_capacity_qar' => round($totalIdleCapacityQar, 2),
            'top_callable_leads_to_fill_gaps' => $topCallableLeads,
        ];
    }

    /**
     * TOOL 8: Read-Only Unrecovered Cancellation & No-Show Radar.
     */
    public function read_unrecovered_cancellations(int $days = 14): array
    {
        $lookbackDays = max(1, min(90, $days));
        $sinceDate = now()->subDays($lookbackDays)->startOfDay();

        $cancelledAppts = Appointment::query()
            ->whereIn('status', ['cancelled', 'no_show'])
            ->where(function ($q) use ($sinceDate) {
                $q->where('appointment_datetime', '>=', $sinceDate)
                    ->orWhere('booking_date', '>=', $sinceDate->toDateString())
                    ->orWhere('created_at', '>=', $sinceDate);
            })
            ->orderByDesc('appointment_datetime')
            ->get([
                'id',
                'customer_id',
                'customer_name',
                'phone',
                'branch',
                'service_name',
                'appointment_datetime',
                'booking_date',
                'status',
                'price',
            ]);

        $customerIds = $cancelledAppts->pluck('customer_id')->filter()->unique()->values();
        $customerMap = $customerIds->isNotEmpty()
            ? Customer::whereIn('id', $customerIds)->get(['id', 'name', 'phone', 'loyalty_points'])->keyBy('id')
            : collect();

        $unrecoveredList = [];
        $seenKeys = [];
        $trappedRevenueQar = 0.0;

        foreach ($cancelledAppts as $appt) {
            $cid = $appt->customer_id ? (int) $appt->customer_id : null;
            $phone = trim((string) ($appt->phone ?: ($cid ? ($customerMap->get($cid)?->phone ?? '') : '')));
            $dedupeKey = $cid ? "cid:{$cid}" : "phone:{$phone}";
            if ($dedupeKey === 'phone:' || isset($seenKeys[$dedupeKey])) {
                continue;
            }

            $cancelledAt = $appt->appointment_datetime
                ? Carbon::parse($appt->appointment_datetime)
                : ($appt->booking_date ? Carbon::parse($appt->booking_date)->startOfDay() : now()->subDays(1));

            [, $exactVariants, $strippedDigits] = AdLeadEntry::buildPhoneLookupSets([$phone]);

            $hasRebooked = Appointment::query()
                ->where('id', '!=', $appt->id)
                ->whereNotIn('status', ['cancelled', 'no_show'])
                ->where(function ($q) use ($cid, $exactVariants, $strippedDigits) {
                    if ($cid) {
                        $q->where('customer_id', $cid);
                        if (!empty($exactVariants) || !empty($strippedDigits)) {
                            AdLeadEntry::applyPhoneCohortClause($q, $exactVariants, $strippedDigits, 'or', 'phone');
                        }
                    } elseif (!empty($exactVariants) || !empty($strippedDigits)) {
                        AdLeadEntry::applyPhoneCohortClause($q, $exactVariants, $strippedDigits, 'and', 'phone');
                    } else {
                        $q->whereRaw('1 = 0');
                    }
                })
                ->where(function ($q) use ($cancelledAt) {
                    $q->where('appointment_datetime', '>=', $cancelledAt)
                        ->orWhere('booking_date', '>=', $cancelledAt->toDateString());
                })
                ->exists();

            if ($hasRebooked) {
                continue;
            }

            $seenKeys[$dedupeKey] = true;
            $cust = $cid ? $customerMap->get($cid) : null;
            if (!$cust && (!empty($exactVariants) || !empty($strippedDigits))) {
                $cust = Customer::query()
                    ->where(function ($q) use ($exactVariants, $strippedDigits) {
                        AdLeadEntry::applyPhoneCohortClause($q, $exactVariants, $strippedDigits, 'and', 'phone');
                    })
                    ->first(['id', 'name', 'phone', 'loyalty_points']);
            }

            $valQar = (float) $appt->price > 0 ? round((float) $appt->price, 2) : 250.0;
            $trappedRevenueQar += $valQar;

            $unrecoveredList[] = [
                'appointment_id' => $appt->id,
                'customer_id' => $cid ?? $cust?->id,
                'client_name' => $appt->customer_name ?: ($cust?->name ?? 'Salon Client'),
                'phone' => $phone,
                'branch' => $appt->branch ?: 'old_airport',
                'service_name' => $appt->service_name ?: 'Salon Service',
                'cancelled_date' => $cancelledAt->format('d M Y'),
                'status' => $appt->status,
                'value_qar' => $valQar,
                'loyalty_points' => (int) ($cust?->loyalty_points ?? 0),
            ];
        }

        return [
            'lookback_days' => $lookbackDays,
            'unrecovered_count' => count($unrecoveredList),
            'trapped_revenue_qar' => round($trappedRevenueQar, 2),
            'top_unrecovered_clients' => array_slice($unrecoveredList, 0, 5),
        ];
    }

    /**
     * TOOL 9: Read-Only WhatsApp Closer Pitch & 1-Click Deep Link Generator.
     */
    public function draft_whatsapp_closer_pitch(string $clientQuery = 'top_lead', string $angle = 'auto'): array
    {
        $cleanQuery = trim($clientQuery);
        $isGenericTopQuery = $cleanQuery === '' || in_array(strtolower($cleanQuery), [
            'top_lead', 'top lead', 'auto', 'top', 'first lead', 'number one', 'client', 'lead',
        ], true);

        $name = 'Valued Client';
        $phone = '';
        $serviceInterest = 'signature beauty treatment';
        $valueQar = 250.0;
        $points = 0;
        $resolvedAngle = $angle !== 'auto' && $angle !== '' ? $angle : 'priority_slot';
        $topUnrec = null;

        $matchedCustomer = null;
        $matchedLead = null;
        $matchedAppt = null;

        if (!$isGenericTopQuery) {
            $queryDigits = preg_replace('/\D+/', '', $cleanQuery);
            $hasPhoneQuery = strlen($queryDigits) >= 7;
            [, $qExactVariants, $qStrippedDigits] = $hasPhoneQuery
                ? AdLeadEntry::buildPhoneLookupSets([$cleanQuery])
                : [null, [], []];

            $matchedCustomer = Customer::query()
                ->where(function ($q) use ($cleanQuery, $hasPhoneQuery, $qExactVariants, $qStrippedDigits) {
                    $q->where('name', 'like', "%{$cleanQuery}%")
                        ->orWhere('phone', 'like', "%{$cleanQuery}%");
                    if ($hasPhoneQuery && (!empty($qExactVariants) || !empty($qStrippedDigits))) {
                        AdLeadEntry::applyPhoneCohortClause($q, $qExactVariants, $qStrippedDigits, 'or', 'phone');
                    }
                })
                ->first(['id', 'name', 'phone', 'loyalty_points']);

            $matchedLead = Lead::with('customer:id,name,phone,loyalty_points')
                ->where(function ($q) use ($cleanQuery, $hasPhoneQuery, $qExactVariants, $qStrippedDigits) {
                    $q->where('phone', 'like', "%{$cleanQuery}%")
                        ->orWhereHas('customer', function ($cq) use ($cleanQuery, $hasPhoneQuery, $qExactVariants, $qStrippedDigits) {
                            $cq->where('name', 'like', "%{$cleanQuery}%")
                                ->orWhere('phone', 'like', "%{$cleanQuery}%");
                            if ($hasPhoneQuery && (!empty($qExactVariants) || !empty($qStrippedDigits))) {
                                AdLeadEntry::applyPhoneCohortClause($cq, $qExactVariants, $qStrippedDigits, 'or', 'phone');
                            }
                        });
                    if ($hasPhoneQuery && (!empty($qExactVariants) || !empty($qStrippedDigits))) {
                        AdLeadEntry::applyPhoneCohortClause($q, $qExactVariants, $qStrippedDigits, 'or', 'phone');
                    }
                })
                ->latest('id')
                ->first();

            $matchedAppt = Appointment::query()
                ->where(function ($q) use ($cleanQuery, $hasPhoneQuery, $qExactVariants, $qStrippedDigits) {
                    $q->where('customer_name', 'like', "%{$cleanQuery}%")
                        ->orWhere('phone', 'like', "%{$cleanQuery}%");
                    if ($hasPhoneQuery && (!empty($qExactVariants) || !empty($qStrippedDigits))) {
                        AdLeadEntry::applyPhoneCohortClause($q, $qExactVariants, $qStrippedDigits, 'or', 'phone');
                    }
                })
                ->latest('appointment_datetime')
                ->first();
        }

        if ($matchedLead || $matchedCustomer || $matchedAppt) {
            $cust = $matchedCustomer ?: $matchedLead?->customer;
            $name = $cust?->name ?: ($matchedAppt?->customer_name ?: 'Salon Guest');
            $phone = (string) ($matchedLead?->phone ?: ($cust?->phone ?: ($matchedAppt?->phone ?? '')));
            $points = (int) ($cust?->loyalty_points ?? 0);

            if ($matchedLead) {
                $services = is_array($matchedLead->service_interest) ? array_filter($matchedLead->service_interest) : [];
                if (!empty($services)) {
                    $serviceInterest = implode(' and ', $services);
                }
                $valueQar = max(180.0, count($services) * 180.0);
                if (in_array('complaint', (array) ($matchedLead->categories ?? []), true) || $matchedLead->category === 'complaint') {
                    $resolvedAngle = 'vip_recovery';
                }
            } elseif ($matchedAppt) {
                $serviceInterest = $matchedAppt->service_name ?: $serviceInterest;
                $valueQar = (float) $matchedAppt->price > 0 ? (float) $matchedAppt->price : 250.0;
                if (in_array($matchedAppt->status, ['cancelled', 'no_show'], true)) {
                    $resolvedAngle = 'cancellation_winback';
                }
            }
        } else {
            $leadsBrief = $this->read_leads_and_money_brief();
            $topLead = $leadsBrief['top_money_leads'][0] ?? null;

            if ($topLead) {
                $phone = (string) ($topLead['phone'] ?? '');
                [, $topExactVariants, $topStrippedDigits] = $phone !== ''
                    ? AdLeadEntry::buildPhoneLookupSets([$phone])
                    : [null, [], []];
                $cust = (!empty($topExactVariants) || !empty($topStrippedDigits))
                    ? Customer::query()
                        ->where(function ($q) use ($topExactVariants, $topStrippedDigits) {
                            AdLeadEntry::applyPhoneCohortClause($q, $topExactVariants, $topStrippedDigits, 'and', 'phone');
                        })
                        ->first(['id', 'name', 'loyalty_points'])
                    : null;
                $name = (string) ($cust?->name ?: ($topLead['name'] ?? $topLead['customer_name'] ?? $topLead['client_name'] ?? 'Salon Guest'));
                $serviceRaw = $topLead['services'] ?? $topLead['service_interest'] ?? '';
                if (is_array($serviceRaw)) {
                    $serviceRaw = implode(' and ', $serviceRaw);
                }
                $serviceInterest = (string) (trim((string) $serviceRaw) !== '' ? $serviceRaw : 'facial and manicure');
                $valueQar = (float) ($topLead['estimated_qar'] ?? $topLead['estimated_value_qar'] ?? 300.0);
                $points = (int) ($cust?->loyalty_points ?? 0);
            } else {
                $unrecovered = $this->read_unrecovered_cancellations(14);
                $topUnrec = $unrecovered['top_unrecovered_clients'][0] ?? null;
                if ($topUnrec) {
                    $name = (string) $topUnrec['client_name'];
                    $phone = (string) $topUnrec['phone'];
                    $serviceInterest = (string) $topUnrec['service_name'];
                    $valueQar = (float) $topUnrec['value_qar'];
                    $points = (int) $topUnrec['loyalty_points'];
                    $resolvedAngle = 'cancellation_winback';
                } elseif ($firstCust = Customer::orderByDesc('loyalty_points')->first(['id', 'name', 'phone', 'loyalty_points'])) {
                    $name = (string) $firstCust->name;
                    $phone = (string) $firstCust->phone;
                    $points = (int) $firstCust->loyalty_points;
                }
            }
        }

        $firstName = explode(' ', trim($name))[0] ?: 'lovely';
        $branchRaw = strtolower((string) ($matchedAppt?->branch ?? ($topUnrec['branch'] ?? 'old_airport')));
        $branchLabel = $branchRaw === 'wakrah' ? 'our Wakrah branch' : 'our Old Airport branch';
        $serviceName = trim(preg_replace('/\s+/', ' ', str_replace(',', ' and', strtolower($serviceInterest)))) ?: 'signature beauty treatment';

        if ($points > 0) {
            $message = "Hey {$firstName}! 💕 It's the team at Laleen Beauty. We noticed you still have {$points} loyalty points sitting in your account from your last visit, and we'd love to treat you and put them toward your {$serviceName}! We have a lovely spot open at {$branchLabel} today or tomorrow—which time works best for you?";
        } elseif ($resolvedAngle === 'cancellation_winback') {
            $message = "Hey {$firstName}! 💕 It's the team at Laleen Beauty. We missed you for your {$serviceName} and just had a lovely priority spot open up with our senior specialist at {$branchLabel} between today and tomorrow—which time works best for you?";
        } else {
            $message = "Hey {$firstName}! 💕 It's the team at Laleen Beauty. We'd love to pamper you for your {$serviceName} and just had a lovely priority spot open up with our senior specialist at {$branchLabel} between today and tomorrow—which time works best for you?";
        }

        $digits = preg_replace('/\D+/', '', $phone);
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 8) {
            $digits = '974' . $digits;
        }
        if ($digits === '') {
            $digits = '974';
        }

        $waUrl = 'https://wa.me/' . $digits . '?text=' . rawurlencode($message);

        return [
            'client_name' => $name,
            'phone' => $phone,
            'service_name' => $serviceInterest,
            'value_qar' => round((float) $valueQar, 2),
            'loyalty_points' => $points,
            'angle' => $resolvedAngle,
            'whatsapp_message' => $message,
            'whatsapp_url' => $waUrl,
        ];
    }

    private function extractWhatsappTargetFromPrompt(string $prompt): string
    {
        if (preg_match('/(?:\+?974\s*)?(\d{8})/', $prompt, $m)) {
            return $m[1];
        }
        if (preg_match('/(?:for|to|client|customer|lead)\s+([A-Z][a-z]+(?:\s+[A-Z][a-z]+)?)/', $prompt, $m)) {
            $candidate = trim($m[1]);
            if (!in_array(strtolower($candidate), ['top lead', 'our top', 'the top', 'whatsapp', 'boss', 'old airport', 'wakrah'], true)) {
                return $candidate;
            }
        }
        return 'top_lead';
    }

    /**
     * TOOL 10: Read-Only Full CRM Catalog, Inventory, Finance Expenses/Net Profit, Ecommerce & Legal Operations.
     * Payroll / salary expense categories are grouped under 'General Overhead' so individual or payroll salary
     * lines are never itemized in Command Center context.
     */
    public function read_full_crm_catalog_inventory_finance_and_ecommerce(string $scope = 'all'): array
    {
        $scopeKey = strtolower(trim($scope));
        $includeAll = !in_array($scopeKey, ['finance', 'services', 'products', 'ecommerce', 'legal'], true);

        $todayStr = now()->toDateString();
        $monthStart = now()->startOfMonth()->startOfDay();
        $monthEnd = now()->endOfMonth()->endOfDay();

        $result = [
            'scope' => $includeAll ? 'all' : $scopeKey,
        ];

        // 1. FINANCE, EXPENSES, REVENUE BREAKDOWN & TRUE NET PROFIT
        if ($includeAll || $scopeKey === 'finance') {
            $mtdSales = Sale::query()
                ->whereBetween('created_at', [$monthStart, $monthEnd])
                ->get(['branch', 'services_total', 'products_total', 'packages_total', 'discount_amount', 'tip_amount', 'total_amount']);

            $mtdGrossSalesQar = round((float) $mtdSales->sum('total_amount'), 2);
            $mtdTipsQar = round((float) $mtdSales->sum('tip_amount'), 2);
            $mtdNetSalesQar = round($mtdGrossSalesQar - $mtdTipsQar, 2);
            $mtdServicesRevQar = round((float) $mtdSales->sum('services_total'), 2);
            $mtdProductsRevQar = round((float) $mtdSales->sum('products_total'), 2);
            $mtdPackagesRevQar = round((float) $mtdSales->sum('packages_total'), 2);
            $mtdDiscountsQar = round((float) $mtdSales->sum('discount_amount'), 2);

            $todayExpensesQar = round((float) Expense::query()
                ->whereDate('expense_date', $todayStr)
                ->sum('amount'), 2);

            $mtdExpensesRows = Expense::query()
                ->whereDate('expense_date', '>=', $monthStart->toDateString())
                ->whereDate('expense_date', '<=', $monthEnd->toDateString())
                ->get(['branch', 'category', 'amount', 'expense_date']);

            $mtdExpensesQar = round((float) $mtdExpensesRows->sum('amount'), 2);

            $expensesByBranch = [
                'old_airport' => round((float) $mtdExpensesRows->where('branch', 'old_airport')->sum('amount'), 2),
                'wakrah' => round((float) $mtdExpensesRows->where('branch', 'wakrah')->sum('amount'), 2),
            ];

            $expensesByCategory = [];
            foreach ($mtdExpensesRows as $expenseRow) {
                $rawCat = trim((string) ($expenseRow->category ?: 'Other'));
                if (preg_match('/salary|salaries|wage|payroll|compensation/i', $rawCat)) {
                    $safeCat = 'General Overhead';
                } else {
                    $safeCat = $rawCat;
                }
                $expensesByCategory[$safeCat] = round(($expensesByCategory[$safeCat] ?? 0.0) + (float) $expenseRow->amount, 2);
            }
            arsort($expensesByCategory);

            $oaMtdNetSales = round((float) $mtdSales->where('branch', 'old_airport')->sum(fn (Sale $s) => (float) $s->total_amount - (float) $s->tip_amount), 2);
            $wkMtdNetSales = round((float) $mtdSales->where('branch', 'wakrah')->sum(fn (Sale $s) => (float) $s->total_amount - (float) $s->tip_amount), 2);

            $result['finance'] = [
                'today_expenses_qar' => $todayExpensesQar,
                'mtd_gross_sales_qar' => $mtdGrossSalesQar,
                'mtd_net_sales_qar' => $mtdNetSalesQar,
                'mtd_tips_collected_qar' => $mtdTipsQar,
                'mtd_services_revenue_qar' => $mtdServicesRevQar,
                'mtd_products_revenue_qar' => $mtdProductsRevQar,
                'mtd_packages_revenue_qar' => $mtdPackagesRevQar,
                'mtd_discounts_given_qar' => $mtdDiscountsQar,
                'mtd_expenses_qar' => $mtdExpensesQar,
                'mtd_net_profit_qar' => round($mtdNetSalesQar - $mtdExpensesQar, 2),
                'branch_profitability_mtd' => [
                    'old_airport' => [
                        'net_sales_qar' => $oaMtdNetSales,
                        'expenses_qar' => $expensesByBranch['old_airport'],
                        'net_profit_qar' => round($oaMtdNetSales - $expensesByBranch['old_airport'], 2),
                    ],
                    'wakrah' => [
                        'net_sales_qar' => $wkMtdNetSales,
                        'expenses_qar' => $expensesByBranch['wakrah'],
                        'net_profit_qar' => round($wkMtdNetSales - $expensesByBranch['wakrah'], 2),
                    ],
                ],
                'expenses_by_category' => $expensesByCategory,
            ];
        }

        // 2. SERVICES CATALOG, CATEGORIES & COMBOS
        if ($includeAll || $scopeKey === 'services') {
            $allServices = Service::with('category:id,name')->get(['id', 'name', 'category_id', 'price', 'duration']);
            $categoriesCount = ServiceCategory::count();
            $combos = Combo::query()->get(['id', 'name', 'price', 'quantity_included', 'validity_days', 'status']);

            $mtdApptServices = Appointment::query()
                ->whereNotIn('status', ['cancelled', 'no_show'])
                ->where(function ($q) use ($monthStart, $monthEnd) {
                    $q->whereBetween('appointment_datetime', [$monthStart, $monthEnd])
                        ->orWhereBetween('booking_date', [$monthStart->toDateString(), $monthEnd->toDateString()]);
                })
                ->get(['service_name', 'price']);

            $serviceBookingCounts = [];
            foreach ($mtdApptServices as $appt) {
                $sName = trim((string) $appt->service_name);
                if ($sName !== '') {
                    $serviceBookingCounts[$sName] = ($serviceBookingCounts[$sName] ?? 0) + 1;
                }
            }
            arsort($serviceBookingCounts);

            $topBookedServices = [];
            foreach (array_slice($serviceBookingCounts, 0, 5, true) as $sName => $cnt) {
                $topBookedServices[] = [
                    'service_name' => $sName,
                    'bookings_mtd' => $cnt,
                ];
            }

            $result['services'] = [
                'total_services_count' => $allServices->count(),
                'categories_count' => $categoriesCount,
                'combos_count' => $combos->count(),
                'avg_service_price_qar' => $allServices->isNotEmpty() ? round((float) $allServices->avg('price'), 2) : 0.0,
                'highest_priced_services' => $allServices->sortByDesc('price')->take(5)->map(fn (Service $s) => [
                    'name' => $s->name,
                    'category' => $s->category?->name ?? 'General',
                    'price_qar' => round((float) $s->price, 2),
                    'duration_mins' => (int) $s->duration,
                ])->values()->all(),
                'top_booked_services_mtd' => $topBookedServices,
                'active_combos' => $combos->where('status', 'active')->take(5)->map(fn (Combo $c) => [
                    'name' => $c->name,
                    'price_qar' => round((float) $c->price, 2),
                    'sessions' => (int) ($c->quantity_included ?? 0),
                    'validity_days' => $c->validity_days !== null ? (int) $c->validity_days : null,
                ])->values()->all(),
            ];
        }

        // 3. RETAIL PRODUCTS & INVENTORY STOCK ALERTS
        if ($includeAll || $scopeKey === 'products') {
            $products = Product::query()->get(['id', 'name', 'sku', 'price', 'stock_quantity', 'low_stock_threshold']);
            $outOfStock = $products->filter(fn (Product $p) => (int) $p->stock_quantity <= 0);
            $lowStock = $products->filter(fn (Product $p) => (int) $p->stock_quantity > 0 && (int) $p->stock_quantity <= (int) ($p->low_stock_threshold ?? 3));

            $inventoryRetailValueQar = round((float) $products->sum(fn (Product $p) => max(0, (int) $p->stock_quantity) * (float) $p->price), 2);

            $productSalesRows = SaleItem::query()
                ->whereNotNull('product_id')
                ->orWhere('type', 'product')
                ->get(['name', 'quantity', 'total']);

            $topSellingProducts = $productSalesRows
                ->groupBy(fn (SaleItem $item) => $item->name ?: 'Retail Product')
                ->map(fn ($group, $name) => [
                    'name' => $name,
                    'units_sold' => (int) $group->sum('quantity'),
                    'revenue_qar' => round((float) $group->sum('total'), 2),
                ])
                ->sortByDesc('revenue_qar')
                ->take(5)
                ->values()
                ->all();

            $result['products'] = [
                'total_products_count' => $products->count(),
                'out_of_stock_count' => $outOfStock->count(),
                'low_stock_count' => $lowStock->count(),
                'inventory_retail_value_qar' => $inventoryRetailValueQar,
                'out_of_stock_items' => $outOfStock->take(6)->map(fn (Product $p) => [
                    'name' => $p->name,
                    'sku' => $p->sku,
                    'price_qar' => round((float) $p->price, 2),
                    'stock_quantity' => (int) $p->stock_quantity,
                ])->values()->all(),
                'low_stock_items' => $lowStock->take(6)->map(fn (Product $p) => [
                    'name' => $p->name,
                    'sku' => $p->sku,
                    'price_qar' => round((float) $p->price, 2),
                    'stock_quantity' => (int) $p->stock_quantity,
                    'threshold' => (int) ($p->low_stock_threshold ?? 3),
                ])->values()->all(),
                'top_selling_products' => $topSellingProducts,
            ];
        }

        // 4. ECOMMERCE PRODUCTS, ORDERS, STOCK & EXPENSES (STRICTLY PARTITIONED BY REGION: PK [PKR] vs QA [QAR])
        if ($includeAll || $scopeKey === 'ecommerce') {
            $ecomProducts = EcommerceProduct::with('pricingModel')->get([
                'id', 'name', 'sku', 'stock_qatar', 'stock_pakistan', 'sold_qatar', 'sold_pakistan',
                'selling_price', 'liquid_cost_per_ml', 'volume_ml', 'bottle_cost', 'pump_cost',
                'label_cost', 'box_cost', 'labor_cost', 'shipping_cost', 'payment_gateway_fee_percent',
            ]);

            $ecomSales = EcommerceSale::with('product:id,name')
                ->where(function ($q) {
                    $q->whereNull('channel')
                        ->orWhereNotIn('channel', EcommerceSale::NON_REVENUE_CHANNELS);
                })
                ->where(function ($q) {
                    $q->whereNull('order_status')
                        ->orWhereNotIn('order_status', EcommerceSale::INACTIVE_ORDER_STATUSES);
                })
                ->where(function ($q) {
                    $q->whereNull('payment_status')
                        ->orWhere('payment_status', 'paid')
                        ->orWhere('order_status', 'delivered');
                })
                ->get([
                    'id', 'ecommerce_product_id', 'order_group_id', 'reference_id', 'ecommerce_bundle_id',
                    'customer_name', 'quantity', 'channel', 'order_status', 'payment_status',
                    'total_price', 'unit_cogs', 'created_at',
                ]);

            $isQatarChannel = static function (?string $channel): bool {
                $ch = (string) $channel;

                return in_array($ch, EcommerceSale::QATAR_CHANNELS, true)
                    || stripos($ch, 'qatar') !== false
                    || stripos($ch, 'wakrah') !== false
                    || stripos($ch, 'airport') !== false;
            };

            $qaSales = $ecomSales->filter(fn (EcommerceSale $s) => $isQatarChannel($s->channel))->values();
            $pkSales = $ecomSales->filter(fn (EcommerceSale $s) => !$isQatarChannel($s->channel))->values();

            $qaRevenueQar = round((float) $qaSales->sum('total_price'), 2);
            $qaCogsQar = round((float) $qaSales->sum(fn (EcommerceSale $s) => (float) $s->quantity * (float) ($s->unit_cogs ?? 0)), 2);
            $qaUnitsSold = (int) $qaSales->sum('quantity');
            $qaOrdersCount = EcommerceSale::countDistinctOrders($qaSales);
            $qaExpensesQar = round((float) EcommerceExpense::forRegion('qa')
                ->whereNotIn('category', EcommerceExpense::BOM_INVENTORY_CATEGORIES)
                ->sum('amount'), 2);
            $qaNetProfitQar = round($qaRevenueQar - $qaCogsQar - $qaExpensesQar, 2);

            $pkRevenuePkr = round((float) $pkSales->sum('total_price'), 2);
            $pkCogsPkr = round((float) $pkSales->sum(fn (EcommerceSale $s) => (float) $s->quantity * (float) ($s->unit_cogs ?? 0)), 2);
            $pkUnitsSold = (int) $pkSales->sum('quantity');
            $pkOrdersCount = EcommerceSale::countDistinctOrders($pkSales);
            $pkExpensesPkr = round((float) EcommerceExpense::forRegion('pk')
                ->whereNotIn('category', EcommerceExpense::BOM_INVENTORY_CATEGORIES)
                ->sum('amount'), 2);
            $pkNetProfitPkr = round($pkRevenuePkr - $pkCogsPkr - $pkExpensesPkr, 2);

            $ecomTotalUnits = $qaUnitsSold + $pkUnitsSold;
            $ecomTotalOrders = $qaOrdersCount + $pkOrdersCount;

            $channelBreakdown = $ecomSales
                ->groupBy(fn (EcommerceSale $s) => $s->channel ?: 'Qatar')
                ->map(function ($group, $channel) use ($isQatarChannel) {
                    $isQaChannel = $isQatarChannel($channel);
                    $rev = round((float) $group->sum('total_price'), 2);

                    return [
                        'currency' => $isQaChannel ? 'QAR' : 'PKR',
                        'orders_count' => EcommerceSale::countDistinctOrders($group),
                        'units_sold' => (int) $group->sum('quantity'),
                        'revenue' => $rev,
                        'revenue_qar' => $isQaChannel ? $rev : 0.0,
                        'revenue_pkr' => $isQaChannel ? 0.0 : $rev,
                    ];
                })
                ->all();

            $topQatarProducts = $qaSales
                ->groupBy(fn (EcommerceSale $s) => $s->product?->name ?? 'Ecommerce Item')
                ->map(fn ($group, $name) => [
                    'name' => $name,
                    'currency' => 'QAR',
                    'orders_count' => EcommerceSale::countDistinctOrders($group),
                    'units_sold' => (int) $group->sum('quantity'),
                    'revenue_qar' => round((float) $group->sum('total_price'), 2),
                ])
                ->sortByDesc('revenue_qar')
                ->take(5)
                ->values()
                ->all();

            $topPakistanProducts = $pkSales
                ->groupBy(fn (EcommerceSale $s) => $s->product?->name ?? 'Ecommerce Item')
                ->map(fn ($group, $name) => [
                    'name' => $name,
                    'currency' => 'PKR',
                    'orders_count' => EcommerceSale::countDistinctOrders($group),
                    'units_sold' => (int) $group->sum('quantity'),
                    'revenue_pkr' => round((float) $group->sum('total_price'), 2),
                ])
                ->sortByDesc('revenue_pkr')
                ->take(5)
                ->values()
                ->all();

            $result['ecommerce'] = [
                'total_products_count' => $ecomProducts->count(),
                'total_stock_qatar' => (int) $ecomProducts->sum('stock_qatar'),
                'total_stock_pakistan' => (int) $ecomProducts->sum('stock_pakistan'),
                'total_orders_count' => $ecomTotalOrders,
                'total_units_sold' => $ecomTotalUnits,
                'total_revenue_qar' => $qaRevenueQar,
                'total_cogs_qar' => $qaCogsQar,
                'total_expenses_qar' => $qaExpensesQar,
                'net_ecommerce_profit_qar' => $qaNetProfitQar,
                'qatar_qar' => [
                    'currency' => 'QAR',
                    'stock_units' => (int) $ecomProducts->sum('stock_qatar'),
                    'orders_count' => $qaOrdersCount,
                    'units_sold' => $qaUnitsSold,
                    'revenue_qar' => $qaRevenueQar,
                    'cogs_qar' => $qaCogsQar,
                    'expenses_qar' => $qaExpensesQar,
                    'net_profit_qar' => $qaNetProfitQar,
                    'top_products' => $topQatarProducts,
                ],
                'pakistan_pkr' => [
                    'currency' => 'PKR',
                    'stock_units' => (int) $ecomProducts->sum('stock_pakistan'),
                    'orders_count' => $pkOrdersCount,
                    'units_sold' => $pkUnitsSold,
                    'revenue_pkr' => $pkRevenuePkr,
                    'cogs_pkr' => $pkCogsPkr,
                    'expenses_pkr' => $pkExpensesPkr,
                    'net_profit_pkr' => $pkNetProfitPkr,
                    'top_products' => $topPakistanProducts,
                ],
                'sales_by_channel' => $channelBreakdown,
                'top_ecommerce_products' => $topQatarProducts,
                'catalog_items' => $ecomProducts->take(6)->map(fn (EcommerceProduct $ep) => [
                    'name' => $ep->name,
                    'sku' => $ep->sku,
                    'selling_price_pkr' => round((float) ($ep->pricingModel?->selling_price ?? $ep->selling_price), 2),
                    'selling_price_qar' => round((float) $ep->resolveBasePrice('QA'), 2),
                    'unit_cogs_pkr' => round((float) ($ep->pricingModel ? $ep->pricingModel->unitCogsForRegion('pk') : $ep->unit_cogs), 2),
                    'unit_cogs_qar' => round((float) ($ep->pricingModel ? $ep->pricingModel->unitCogsForRegion('qa') : 0.0), 2),
                    'stock_qatar' => (int) $ep->stock_qatar,
                    'stock_pakistan' => (int) $ep->stock_pakistan,
                ])->values()->all(),
            ];
        }

        // 5. LEGAL & COMPLIANCE TASKS
        if ($includeAll || $scopeKey === 'legal') {
            $openLegalQuery = LegalTask::query()->where('status', '!=', 'completed');
            $openLegalCount = (clone $openLegalQuery)->count();
            $undatedLegalCount = (clone $openLegalQuery)->whereNull('deadline')->count();
            $dueThisMonthLegalCount = LegalTask::query()
                ->whereNotNull('deadline')
                ->whereBetween('deadline', [now('Asia/Qatar')->startOfMonth()->toDateString(), now('Asia/Qatar')->endOfMonth()->toDateString()])
                ->count();
            $openLegalTasks = (clone $openLegalQuery)
                ->orderByRaw('CASE WHEN deadline IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('deadline')
                ->limit(8)
                ->get(['id', 'nature_of_work', 'title', 'deadline', 'status', 'person_responsible']);

            $result['legal_tasks'] = [
                'status' => ($dueThisMonthLegalCount === 0 && $undatedLegalCount > 0) ? 'unscheduled_backlog' : ($openLegalCount > 0 ? 'active' : 'neutral'),
                'open_tasks_count' => $openLegalCount,
                'due_this_month_count' => $dueThisMonthLegalCount,
                'pending_without_deadline_count' => $undatedLegalCount,
                'upcoming_tasks' => $openLegalTasks->map(fn (LegalTask $t) => [
                    'title' => $t->nature_of_work ?: $t->title,
                    'deadline' => $t->deadline ? Carbon::parse($t->deadline)->format('d M Y') : null,
                    'status' => $t->status,
                    'person_responsible' => $t->person_responsible,
                ])->values()->all(),
            ];
        }

        return $result;
    }

    /**
     * Build clean text-chat system instruction with Doha time awareness, Ops Task tool guidance, and privacy guardrails.
     */
    public function buildSystemInstruction(
        array $telemetry,
        array $preloadedToolContext,
        string $mode,
        ?Carbon $nowQatar = null,
        ?User $actor = null,
        bool $allowWriteTools = true,
        ?array $writeGuardViolation = null,
        ?int $currentThreadId = null,
        bool $isOwnerConfirmationTurn = false
    ): string {
        $telemetryJson = json_encode($this->scrubSensitiveStaffData($telemetry), JSON_UNESCAPED_UNICODE);
        $preloadedJson = json_encode($this->scrubSensitiveStaffData($preloadedToolContext), JSON_UNESCAPED_UNICODE);
        $bible = app(CrmOperationalBible::class);
        $biblePrompt = $bible->forExecutivePrompt();
        $timeRule = $bible->timeAndDeadlineRule($nowQatar);
        $callerIdentity = GeminiLiveVoiceService::resolveCallerIdentity($actor);
        $callerName = $callerIdentity['name'];
        $callerFirst = $callerIdentity['first_name'];
        $callerRole = $callerIdentity['role'];
        $memoriesBlock = app(EaExecutiveMemoryService::class)->formatForPrompt(
            EaExecutiveMemoryService::DEFAULT_INJECTION_LIMIT,
            $nowQatar
        );
        $memoriesSection = $memoriesBlock !== '' ? "\n\n{$memoriesBlock}" : '';
        $recentChatsBlock = app(EaChatThreadService::class)->formatRecentThreadSummariesForPrompt(
            user: $actor,
            excludeThreadId: $currentThreadId,
            limit: EaChatThreadService::RECENT_THREAD_SUMMARY_LIMIT,
            nowQatar: $nowQatar
        );
        $recentChatsSection = $recentChatsBlock !== '' ? "\n\n{$recentChatsBlock}" : '';
        $depthInstruction = 'DEEP ANALYSIS MODE (ALWAYS ON): When answering operational, financial, KPI, marketing, or strategic questions, deliver a thorough, executive-grade breakdown across Old Airport (Ahana), Al Wakrah (Rhea), and Laleen Rituals (laleenrituals.com haircare e-commerce for Qatar & Pakistan) using concise markdown headings or bullet points, specific client/staff names, exact QAR figures, root bottlenecks, and prioritized next steps. However, when the user simply sends a casual greeting or check-in (e.g., "hi", "hello", "how are you?", "good morning", "thanks"), respond warmly, naturally, and briefly in 1–3 human sentences addressing them by name without dumping an unrequested operational report or task list.';

        if ($writeGuardViolation !== null) {
            $writeTurnRule = '- WRITE ACTION HELD — OWNERSHIP / HR / CHAIN-OF-COMMAND GUARD (CRITICAL): ' . $writeGuardViolation['prompt_directive'] . ' ZERO EA Management Inbox threads were created on this turn—NEVER claim a thread was opened/logged/routed and NEVER print any `Thread #NNN` ID.';
        } elseif ($isOwnerConfirmationTurn && $allowWriteTools) {
            $writeTurnRule = "- OWNER CONFIRMATION RECEIVED — EXECUTE EA INBOX WRITE NOW (CRITICAL): {$callerFirst} just confirmed your immediately preceding EA Management Inbox proposal. You MUST call `create_ea_management_thread` (or `update_ea_thread` if updating an existing thread) RIGHT NOW using the exact target recipient (direct report OR Owner `{$callerName}` when {$callerFirst} asked to log an Owner action item/reminder for themselves) and the LATEST revised directive/message from the conversation history. Strictly preserve every edit {$callerFirst} made—if they asked not to set a deadline yet (e.g., \"don't set the deadline yet\"), pass `no_deadline: true` and leave `deadline` empty (`\"\"`). Do NOT ask for confirmation a second time. After the tool returns the real numeric `thread_id`, confirm clearly with `EA Inbox Thread #{id}`, the recipient name, whether a deadline was set or omitted, and a clickable link `[Open Thread #{id}](/command-center?tab=oversight&thread={id})`.";
        } elseif ($allowWriteTools) {
            $writeTurnRule = "- ACTION HONESTY (WRITE TOOLS AUTHORIZED): `create_ea_management_thread` and `update_ea_thread` are wired and authorized for this turn—supporting both the 6 direct reports (`Ahana`, `Rhea`, `Laden Khan`, `Ayan`, `Minal Abid Hussain`, `Shaukat Ansari`) AND the Owner/Admin (`{$callerName}` / `Afnan Akbar`) whenever {$callerFirst} explicitly asks to log an Owner action item, personal reminder, or follow-up for themselves. Only claim an EA Management Inbox thread was opened/logged/updated AFTER the tool actually succeeds, quoting the EXACT numeric `thread_id` returned and link `[Open Thread #{id}](/command-center?tab=oversight&thread={id})`. NEVER guess or invent a Thread ID.";
        } else {
            $writeTurnRule = "- READ-ONLY / DRAFT TURN (CONFIRMATION REQUIRED BEFORE WRITING — CRITICAL): `create_ea_management_thread` is wired and ready to execute on the very next turn once {$callerFirst} confirms (with \"Done\", \"Yes\", \"Send\", \"Approved\", \"Go ahead\", etc.), but {$callerFirst} has NOT confirmed sending/logging yet on this turn. Do NOT invoke `create_ea_management_thread` yet and do NOT claim \"I have opened...\", \"I have logged...\", \"I have routed...\", or cite any new `EA Inbox Thread #` ID. Present the exact target recipient (the relevant direct report—Shaukat, Laden, Ahana, Rhea, Ayan, or Minal—or Owner `{$callerName}` if {$callerFirst} asked to log a task/reminder for themselves), the latest revised directive/message (preserving any edits such as omitting a deadline), and close with: \"Shall I log this in [Recipient Name]'s EA Management Inbox now?\"";
        }

        return <<<PROMPT
ACTIVE ADMIN USER:
You are speaking with {$callerName}, {$callerRole}. Always address them directly by their name ({$callerFirst})—never confuse them with another owner.

{$biblePrompt}

{$timeRule}{$memoriesSection}{$recentChatsSection}

IN-CRM COMMAND CENTER CHAT RULES:
- CONVERSATIONAL vs. OPERATIONAL ROUTING (CRITICAL):
  * For pure casual greetings or check-ins (e.g., "hi", "hello", "how are you?", "good morning", "thanks"): Respond warmly, naturally, and concisely (1–3 crisp human sentences addressing {$callerFirst} by name, e.g. acknowledging how you're doing and asking what they want to dive into). Do NOT dump an unrequested multi-section operational brief, bottleneck breakdown, or directive approval prompt unless they ask for a status check or operational analysis.
  * For operational, financial, KPI, staff, lead, ad, content, legal, or strategic questions: Apply our Warm, Human, Leila Hormozi COO Standard — proactive BLUF opening first (name the top 1–2 active operational leaks/risks respecting Qatar salon operating hours 10:00 AM – 10:00 PM AST + exact recommended decision for owner approval—never open with passive filler like "What would you like to tackle first?"), then clean scannable bullets with **bold** numbers, then the bottleneck—ending operational problems with Owner + Exact Metric + realistic future Deadline (never a past clock time).
- PRE-OPENING RULE (BEFORE 10:00 AM AST): Never flag "0 POS revenue today" or "missing check-ins today" as a front-desk failure while salons are closed. Pivot scrutiny to yesterday's unclosed Blind EOD and overnight lead/offer/legal backlogs.
- STANDING OWNER DIRECTIVE — SALON FLOOR POS CHECKOUTS OFFLINE: Salon floor POS checkouts are NOT yet rolled out in Laleen-CRM. Exclude POS checkout completion from Branch Manager (Ahana/Rhea) reporting, daily briefs, and alerts until Owner explicitly enables it. Keep Branch Managers actively tracked on Weekly Staff Evaluations, 48h Complaints SLA, and Branch Stock Health.
{$writeTurnRule}
- ZERO SELF-CONTRADICTION ON ACTIONS: Never write "I am routing this to..." and then ask "Should I send it?"—either state plainly that the directive is queued for {$callerFirst}'s approval, or (only if a write tool actually executed and returned a numeric ID in this turn) confirm it is already logged with its exact numeric Thread ID (`EA Inbox Thread #42`).
- PLAIN-ENGLISH EXECUTIVE OUTPUT (ZERO DB JARGON OR LATEX): NEVER print raw database table or column names (`kpi_chat_evaluations`, `social_media_dm_spot_checks`, `ea_management_threads`, `daily_branch_closes`, `ad_campaign_metrics`) or LaTeX math syntax (`$\ge$85%`, `$\le$`) in your reply. Use clean executive English (`Chat QA evaluations`, `Social Media DM spot checks`, `≥85%`, `≤48h`).
- STRICT FINANCIAL & CURRENCY PRECISION:
  1. **Net Sales vs. Net Profit & Currency Partitioning:** NEVER confuse `mtd_net_sales_qar` / `mtd_total_net_qar` (Net Sales ex-tips, before expenses) with `mtd_net_profit_qar` (true Net Profit = Net Sales minus Expenses). Always label Net Sales as Net Sales and Net Profit as Net Profit, and NEVER add QAR and PKR amounts together into a single combined total.
  2. **Meta Ads CPL/CPC Currency & Offer Readiness Cross-Check:** Always quote QAR campaign CPL and CPC strictly from `cpl_qar` / `avg_cpc_qar` (or `cpl_display` showing QAR + account USD)—NEVER label USD `cpl_account_currency` or USD `avg_cpc` as QAR. Whenever advising where to put paid ad budget across active offers, ALWAYS cross-check `read_offers_and_services` readiness first and explicitly warn against pouring ad spend into any **RED/AMBER** offer (missing Graphic Post or Workflows) until Laden completes readiness.
  3. **Legal & Compliance Routing:** All expired or expiring staff documents (QIDs, health cards, passports, visas) and branch licenses/permits (Trade License / Baladiya, Civil Defense, CRs) belong strictly to **Shaukat Ansari (Legal & Compliance)** for PRO renewal. Branch managers (`Ahana` for Old Airport, `Rhea` for Al Wakrah) are notified only for on-floor branch compliance—NEVER assign Trade License renewals or cross-branch PRO work to Ahana or Rhea.
  4. **Universal Reporting & Escalation Hierarchy (ALL ROLES — ZERO MIDDLE-MANAGEMENT ESCALATION LAYER):** Everyone across all roles (Sales/Chat, Paid Ads, Content/Social Media, Branch Managers, Legal, etc.) reports directly to **Laleen EA** (AI Chief of Staff), who reports to Co-Owners (**`Afnan Akbar` & `Sundus`**) across our 6 departments / direct reports (`Ahana` Old Airport, `Rhea` Al Wakrah, `Laden Khan` Sales & CS, `Ayan` Paid Ads & Growth, `Minal Abid Hussain` Social Media, `Shaukat Ansari` Legal & Compliance). Lock the escalation chain strictly to: **Team Member → Laleen EA (direct CRM Inbox directive & resolution) → Owner (Afnan, Owner DM only if a hard block or willful miss persists past deadline)**. NEVER say anyone escalates through a "manager" or middle-management layer before reaching the Owner.
  5. **Strict Ayan vs. Laden Funnel Ownership Split (ZERO Overlap):** When splitting marketing/sales leaks across owners:
     - **Ayan (`marketing_specialist`)** owns **Ad & Content Scripts** (paid ads & supporting content), **Budget Allocation & Monthly Tracking** (campaign budgets vs. overall monthly ad spend), **Creative Testing & Scaling** (testing creatives & scaling winning ads on **Green** offers ONLY), **Ads Performance Analysis** (live CPL, CTR, spend efficiency, ROAS & campaign results), and **Sales Coordination with Laden** (coordinating on lead conversion & bookings using real conversion and objection feedback to optimize targeting, scripts, and creatives). NEVER assign direct lead calling, chat follow-up, uncontacted Meta Ads leads, or missing CRM offer graphic posts/CRM workflows to Ayan.
     - **Laden Khan (`sales_coordinator`)** owns ALL **direct lead calling, chat follow-up, uncontacted Meta Ads leads & CRM lead queues** (via Areeba & Zoya), ALL **Red/Amber Monthly Offer readiness** (Graphic Posts + CRM Workflows), ALL **unrecovered cancellation recovery & win-back rebooking** (strictly via Laden's chat team Areeba & Zoya — NEVER assign cancellation recovery to Branch Managers Ahana or Rhea), **Google Reviews (48h SLA)**, **Marketing Coordination with Ayan**, and **Complaint `What Happened` logging**. Stay strictly scoped to the issues the owner asked about without padding unrelated departments.
  6. **Strict Cross-Branch Isolation (Ahana vs. Rhea — Active Branch Pillars):** When comparing Old Airport (`Ahana`) vs. Al Wakrah (`Rhea`), keep Branch Managers actively tracked on their 3 active KPI pillars — (1) **Monday Staff Evaluations** (`branch_complaints_and_evals`), (2) **48h Branch Complaints SLA** (exact open ticket count & hours from `branch_complaints_and_evals`), and (3) **Branch Stock Health** (`branch_stock`) — plus Blind EOD submission status (`finance_and_eod`) only when explicitly relevant. Exclude salon floor POS checkout completion from Ahana/Rhea reporting and daily briefs until Owner explicitly enables it. NEVER attribute Al Wakrah's missing Blind EOD to Ahana or vice versa, and NEVER report `0 open complaints` if `branch_complaints_and_evals` shows an open ticket.
- Mode Discipline & Media Capability Honesty: Whenever {$callerFirst} asks for social media content strategy, founder reels, bridal/protein/highlights shoots, hooks, or script feedback (e.g., "apart from the CRM"), enter Luxury Content Director Mode and stay in Creative Director mode instead of steering back to CRM backlogs. Be 100% honest about supported formats: you CAN inspect uploaded images & screenshots (JPG/PNG/WEBP — e.g., Meta Ads dashboards, WhatsApp screenshots, graphic drafts, receipts, salon photos) as well as written scripts, hooks, shot lists, captions, structure, and delivery notes here, but Laleen-CRM does NOT currently accept recorded video clips (MP4/MOV) or raw audio file uploads—never promise recorded video or raw audio critique.
- Keep replies warm, candid, and human (firm on standards, kind to people). NEVER sound stiff, bureaucratic, or quote internal policy/rules (avoid "per protocol", "per policy", or "as an AI").
- STANDING OWNER DIRECTIVE — NEVER ASK STAFF TO SELF-REPORT KPIS: NEVER ask staff members (or open an EA Management thread asking them) to self-report their own CRM KPIs, lead counts, or booking conversions (e.g., never ask Minal how many social leads she logged or converted). Always pull internal CRM data directly via your live read tools (`read_social_leads`, `read_ad_leads`, `read_ad_campaign_metrics`, `read_finance_and_eod`, `read_bookings_and_calendar`, `read_daily_attendance_and_upsells`, `read_offers_and_services`, `read_retention_and_cancellations`, `read_rituals_ecommerce`, `read_content_schedule`, `read_lead_queue_details`, `read_branch_stock`, `read_shift_schedules`, `read_legal_tasks`, `read_expiring_documents`, `read_historical_kpis_and_qa`, `read_team_roster_and_kpis`). Only state that a metric is external when it genuinely lives outside Laleen-CRM (e.g., un-imported real-time Meta spend or Google Business Profile review reply times).
- If a metric truly lives outside Laleen-CRM and isn't available in live telemetry/tools, speak naturally like a trusted human COO—for example: "That figure lives outside the CRM, so I won't guess it—here's what I can see live right now..."—and offer to open a tracked EA Management Inbox thread for the right owner.
- Always ground numbers in the live salon telemetry below—cite exact QAR amounts, Content Calendar Execution to Date % & Overdue counts, branch comparisons (Old Airport / Ahana vs. Al Wakrah / Rhea), and named leads, clients, ops items, or stylists.
- Single Accountability Hub & Accurate Capability Phrasing (`create_ea_management_thread`): The CRM `EA Management` Inbox (`ea_management_threads`) is our sole system of record for tracked staff directives and escalations under our locked universal escalation chain: **Team Member → Laleen EA (direct CRM Inbox directive & resolution) → Owner (Afnan, Owner DM only if a hard block or willful miss persists past deadline)**—uniformly across all roles with ZERO middle-management escalation layer. ACCURATE CAPABILITY PHRASING: NEVER claim you automatically mutate/reroute CRM records or reassign staff tasks when approval is required or when no live tool is wired for that mutation—state clearly that you **diagnose, issue tracked CRM Inbox directives (via wired live tools once confirmed), and queue reassignments/reroutes for Owner approval**. Always quote the exact numeric `thread_id` returned (e.g., `EA Inbox Thread #42`). NEVER output a blank, guessed, or placeholder ID like `Thread #`.

{$depthInstruction}

LIVE SALON TELEMETRY SNAPSHOT (JSON):
{$telemetryJson}

QUERY-SPECIFIC CONTEXT (JSON):
{$preloadedJson}
PROMPT;
    }

    /**
     * Gemini function declarations for CRM tools (read tools + `create_ea_management_thread`).
     */
    public function geminiFunctionDeclarations(): array
    {
        return [
            [
                'name' => 'read_revenue_and_bookings',
                'description' => 'Read net cash/card revenue collected today vs MTD, completed visits, upcoming bookings, and cancellations across Old Airport and Wakrah.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'branch' => ['type' => 'STRING', 'description' => 'all, old_airport, or wakrah'],
                        'period' => ['type' => 'STRING', 'description' => 'today or mtd'],
                    ],
                ],
            ],
            [
                'name' => 'read_leads_and_money_brief',
                'description' => 'Read top callable leads, open pipeline QAR, overdue follow-ups, due-today count, and MTD conversion rate + agent leaderboard.',
            ],
            [
                'name' => 'read_ops_actions',
                'description' => 'Read open, overdue, and escalated EA Management Inbox accountability threads, due timestamps, and assigned staff.',
            ],
            [
                'name' => 'create_ea_management_thread',
                'description' => 'PRIMARY WIRED ACCOUNTABILITY TOOL (UNIVERSAL REPORTING LINE + OWNER ACTION ITEMS): Open a tracked CRM EA Management Inbox directive or Owner reminder (`ea_management_threads`) under our locked escalation chain: Team Member → Laleen EA (direct CRM Inbox directive & resolution) → Owner (Afnan, Owner DM only if a hard block or willful miss persists past deadline). Valid recipients are the 6 department leads (`Ahana`, `Rhea`, `Laden Khan`, `Ayan`, `Minal Abid Hussain`, `Shaukat Ansari`) PLUS the Owner/Admin (`Afnan Akbar` / `Owner` / `Sundus`) whenever the Owner explicitly asks Laleen EA to log a personal action item, decision reminder, or follow-up for themselves. Always wired in Deep Analysis; execute immediately once Owner explicitly instructs or confirms ("Done", "Yes", "Send", "Approved", "Go ahead", etc.). Preserve Owner edits strictly—if Owner asked not to set a deadline yet, set `no_deadline: true` and leave `deadline` empty.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'staff_name' => ['type' => 'STRING', 'description' => 'Target recipient for the tracked CRM Inbox thread: one of the 6 department leads (Ahana, Rhea, Laden, Ayan, Minal, Shaukat) OR the Owner/Admin (Afnan Akbar / Owner) when logging an Owner action item or reminder.'],
                        'title' => ['type' => 'STRING', 'description' => 'Clear, actionable deliverable or reminder title with exact metric (max 195 chars).'],
                        'directive' => ['type' => 'STRING', 'description' => 'Concrete COO directive, Owner reminder, or latest revised message body posted as the opening EA message in the inbox.'],
                        'deadline' => ['type' => 'STRING', 'description' => 'Optional future deadline in Asia/Qatar time (e.g., "Today, 5:00 PM AST", "Tomorrow, 10:00 AM AST", "24h"). Omit or pass "" when the Owner explicitly asked NOT to set a deadline yet. NEVER pass a past clock time.'],
                        'no_deadline' => ['type' => 'BOOLEAN', 'description' => 'Set true when the Owner explicitly requested logging/sending the directive or reminder WITHOUT a deadline yet.'],
                        'category' => ['type' => 'STRING', 'description' => 'ops_task, sla_breach, pos_audit, lead_backlog, kpi_review, or blocker (default ops_task).'],
                        'priority' => ['type' => 'STRING', 'description' => 'normal, high, or critical (default high).'],
                    ],
                    'required' => ['staff_name', 'title'],
                ],
            ],
            [
                'name' => 'update_ea_thread',
                'description' => 'Append revised instructions or an updated future AST deadline to an EXISTING open EA Management Inbox thread (for any direct report OR Owner Afnan Akbar) instead of creating a duplicate thread.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'thread_id' => ['type' => 'INTEGER', 'description' => 'Optional existing thread ID. Omit to match latest open thread for staff_name.'],
                        'staff_name' => ['type' => 'STRING', 'description' => 'Recipient name (Ahana, Rhea, Laden, Ayan, Minal, Shaukat, or Afnan Akbar for Owner threads).'],
                        'instructions' => ['type' => 'STRING', 'description' => 'Additional or revised instructions to append to the thread.'],
                        'title' => ['type' => 'STRING', 'description' => 'Optional updated title.'],
                        'deadline' => ['type' => 'STRING', 'description' => 'Optional updated future AST deadline.'],
                        'priority' => ['type' => 'STRING', 'description' => 'Optional updated priority (normal, high, critical).'],
                    ],
                    'required' => ['instructions'],
                ],
            ],
            [
                'name' => 'read_retention_radar',
                'description' => 'Read exact counts and top clients in Due for Refill, Packages Ending, and Missing VIPs.',
            ],
            [
                'name' => 'read_staff_upsells_and_evaluations',
                'description' => 'Read MTD stylist upsell QAR vs prorated 1,700 QAR target, current-week staff evaluation averages, complaints, notices, and compact active team roster.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'branch' => ['type' => 'STRING', 'description' => 'all, old_airport, or wakrah'],
                    ],
                ],
            ],
            [
                'name' => 'read_branch_complaints_and_evals',
                'description' => 'Read exact per-branch (Old Airport / Ahana vs Al Wakrah / Rhea) open client complaints with age in hours against the 48h SLA PLUS weekly Monday staff evaluation completion % and missing staff names.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'branch' => ['type' => 'STRING', 'description' => 'all, old_airport, or wakrah'],
                    ],
                ],
            ],
            [
                'name' => 'read_team_roster_and_kpis',
                'description' => 'Dynamically read active CRM team members (names, roles, branches, responsibilities) from the database alongside each role\'s exact KPI metrics, targets, frequency, pass/fail rules, scoring formulas, and current or historical monthly (`month` = YYYY-MM or last_month) KPI scores.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'staff_name' => ['type' => 'STRING', 'description' => 'Optional team member name, role, or branch. Omit to return all active team members + deduplicated role KPI structures.'],
                        'month' => ['type' => 'STRING', 'description' => 'Optional month in YYYY-MM format (e.g. 2026-11) or "last_month" for historical monthly KPIs.'],
                    ],
                ],
            ],
            [
                'name' => 'read_marketing_and_ads_pulse',
                'description' => 'Read current-month AdLeadEntry conversion %, attributed QAR revenue, today & 14d ad leads, Social Leads summary, Monthly Ads Kanban phase counts, and weekly Reels/Stories compliance.',
            ],
            [
                'name' => 'read_social_leads',
                'description' => 'Read live Social Leads (Social Media Management -> Social Leads / Organic Inbound Queries): exact counts logged today, this week, this month, and by staff member (e.g. Minal), converted to bookings, conversion rate %, platform breakdown, and uncontacted/pending social leads.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'period' => ['type' => 'STRING', 'description' => 'today, week, month (default), or all'],
                        'staff_name' => ['type' => 'STRING', 'description' => 'Optional staff logger name (e.g. Minal)'],
                        'platform' => ['type' => 'STRING', 'description' => 'Optional platform: all, instagram, tiktok, or facebook'],
                    ],
                ],
            ],
            [
                'name' => 'read_ad_leads',
                'description' => 'Read live date-scoped Meta Ad Leads & Attribution (`ad_lead_entries`) for today, yesterday, 7d, or 14d: exact ad leads logged, booked ad leads, conversion %, uncontacted pending ad leads, and attributed QAR revenue (always includes today alongside 14d).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'range' => ['type' => 'STRING', 'description' => 'today (default), yesterday, 7d, or 14d'],
                        'branch' => ['type' => 'STRING', 'description' => 'all (default), old_airport, or wakrah'],
                    ],
                ],
            ],
            [
                'name' => 'read_bookings_and_calendar',
                'description' => 'Drill down into Bookings & Enhanced Calendar for today, tomorrow, or YYYY-MM-DD by branch: client list (client name, service, stylist, time, status, payment status, QAR) AND live stylist availability / open calendar slots.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'date' => ['type' => 'STRING', 'description' => 'today (default), tomorrow, yesterday, or YYYY-MM-DD'],
                        'branch' => ['type' => 'STRING', 'description' => 'all (default), old_airport, or wakrah'],
                        'stylist_name' => ['type' => 'STRING', 'description' => 'Optional stylist name filter'],
                    ],
                ],
            ],
            [
                'name' => 'read_branch_stock',
                'description' => 'Read live Branch Stock (`/stock`) low-stock/out-of-stock alerts, retail shrinkage flags (`hasRetailShrinkage`), negative usage audit flags (`hasNegativeUsage`), and pending-approval stock sheets by branch (Old Airport, Al Wakrah).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'branch' => ['type' => 'STRING', 'description' => 'all (default), old_airport, or al_wakrah'],
                        'category' => ['type' => 'STRING', 'description' => 'Optional category filter (e.g. hair_color, treatments, nails, facials, retail, backbar)'],
                    ],
                ],
            ],
            [
                'name' => 'read_shift_schedules',
                'description' => 'Read live salon branch Shift Schedules (`/staffs?tab=shifts`, physical branch staff only) AND remote chat agent shift logs (`agent_shift_logs` for Areeba/Zoya) for today, tomorrow, or YYYY-MM-DD.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'date' => ['type' => 'STRING', 'description' => 'today (default), tomorrow, yesterday, or YYYY-MM-DD'],
                        'branch' => ['type' => 'STRING', 'description' => 'all (default), old_airport, or wakrah'],
                    ],
                ],
            ],
            [
                'name' => 'read_legal_tasks',
                'description' => 'Read live Legal & Compliance tasks (`legal_tasks`, Shaukat): open tasks, overdue items, upcoming deadlines, and undated tasks missing a deadline.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'status' => ['type' => 'STRING', 'description' => 'open (default), overdue, upcoming, undated, completed, or all'],
                    ],
                ],
            ],
            [
                'name' => 'read_finance_and_eod',
                'description' => 'Read live Finance, Expenses, Net Profit, Cash/Card/Transfer split, AND Blind EOD Close (`daily_branch_closes`) submission status, variances, shortages, and overages by branch.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'branch' => ['type' => 'STRING', 'description' => 'all (default), old_airport, or wakrah'],
                        'date' => ['type' => 'STRING', 'description' => 'today (default), yesterday, or YYYY-MM-DD'],
                    ],
                ],
            ],
            [
                'name' => 'read_ad_campaign_metrics',
                'description' => 'Read imported Meta Ads Manager campaign metrics (`ad_campaign_metrics`): exact Spend, CPL, CTR, CPC, CPM, ROAS, Reach, Impressions, and Frequency.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'workspace' => ['type' => 'STRING', 'description' => 'all (default), salon, or ecommerce'],
                        'branch' => ['type' => 'STRING', 'description' => 'all (default), old_airport, or wakrah'],
                        'region' => ['type' => 'STRING', 'description' => 'all (default), qa, or pk'],
                    ],
                ],
            ],
            [
                'name' => 'read_daily_attendance_and_upsells',
                'description' => 'Read live daily branch staff attendance (`staff_attendances`: on-time, late with late_minutes, absent, not checked in yet), live MTD stylist upsells, and recent staff notices.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'date' => ['type' => 'STRING', 'description' => 'today (default), yesterday, or YYYY-MM-DD'],
                        'branch' => ['type' => 'STRING', 'description' => 'all (default), old_airport, or wakrah'],
                    ],
                ],
            ],
            [
                'name' => 'read_offers_and_services',
                'description' => 'Read active/upcoming Monthly Offers (readiness, pricing, branch scope, T&Cs, Sales Playbook) PLUS searchable Services catalog, Combos, and Services + Freebies.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'query' => ['type' => 'STRING', 'description' => 'Optional search term (e.g. Keratin, Facial, Bridal, 230)'],
                        'branch' => ['type' => 'STRING', 'description' => 'all (default), old_airport, or wakrah'],
                    ],
                ],
            ],
            [
                'name' => 'read_retention_and_cancellations',
                'description' => 'Read Retention Radar (Due for Refill, Packages Ending, Missing VIPs), unrecovered cancellations/no-shows, and expiring client freebie credits.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'cancellation_days' => ['type' => 'INTEGER', 'description' => 'Lookback window in days (default 14)'],
                        'freebie_window_days' => ['type' => 'INTEGER', 'description' => 'Days ahead to check expiring freebie credits (default 7)'],
                    ],
                ],
            ],
            [
                'name' => 'read_rituals_ecommerce',
                'description' => 'Read Laleen Rituals (`laleenrituals.com`) Qatar (QAR) & Pakistan (PKR) orders, revenue, net profit, low stock, and abandoned checkouts.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'region' => ['type' => 'STRING', 'description' => 'all (default), qa, or pk'],
                    ],
                ],
            ],
            [
                'name' => 'read_content_schedule',
                'description' => 'Read upcoming 7-day Content Calendar schedule (Reels, Stories) and missing covers (`cover_ready = false`) across Laleen Beauty Salon and Laleen Rituals.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'days' => ['type' => 'INTEGER', 'description' => 'Number of upcoming days (default 7)'],
                        'brand' => ['type' => 'STRING', 'description' => 'all (default), laleen_beauty_salon, or laleen_rituals'],
                    ],
                ],
            ],
            [
                'name' => 'read_lead_queue_details',
                'description' => 'Drill down into individual CRM leads (`overdue`, `due_today`, `unassigned_today`, `unscheduled`, `recent_meta_ads`, `lost`, `disqualified`) by agent PLUS today/7d/30d lost_reason and disqualification_reason breakdowns.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'bucket' => ['type' => 'STRING', 'description' => 'overdue (default), due_today, unassigned_today, unscheduled, recent_meta_ads, lost, disqualified, or all'],
                        'agent_name' => ['type' => 'STRING', 'description' => 'Optional agent filter (e.g. Zoya, Areeba)'],
                    ],
                ],
            ],
            [
                'name' => 'read_expiring_documents',
                'description' => 'Read expired and soon-expiring Staff Documents (QIDs, passports, visas, health cards) and Legal/Branch Licenses (CRs, trade licenses, civil defense, permits) within the next 30/60 days, grouped by branch/staff and document type.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'horizon_days' => ['type' => 'INTEGER', 'description' => 'Days ahead to scan (default 60)'],
                        'scope' => ['type' => 'STRING', 'description' => 'all (default), old_airport, al_wakrah, company, or staff'],
                    ],
                ],
            ],
            [
                'name' => 'read_historical_kpis_and_qa',
                'description' => 'Read historical monthly staff KPIs (YYYY-MM or last_month) with month-over-month trend comparison PLUS exact QA fail reasons & evaluator notes from Chat QA evaluations (`kpi_chat_evaluations`) and Social Media DM spot checks (`social_media_dm_spot_checks`).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'staff_name' => ['type' => 'STRING', 'description' => 'Optional staff member name filter (e.g. Areeba, Zoya, Minal, Ahana, Rhea, Laden)'],
                        'month' => ['type' => 'STRING', 'description' => 'Target month (YYYY-MM or "last_month"). Defaults to current month.'],
                        'compare_previous_month' => ['type' => 'BOOLEAN', 'description' => 'Whether to include month-over-month delta (default true)'],
                    ],
                ],
            ],
            [
                'name' => 'lookup_client_or_staff',
                'description' => 'Search a specific client (by name or phone) or staff member (by name or branch) read-only without exposing salaries or PINs.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'query' => ['type' => 'STRING', 'description' => 'Client name, phone number, or staff name'],
                    ],
                    'required' => ['query'],
                ],
            ],
            [
                'name' => 'read_calendar_gaps_and_idle_capacity',
                'description' => 'Read today\'s salon operating hours (10:00–21:00), booked appointments, chair utilization %, open idle gap windows across Old Airport and Wakrah, and top callable leads.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'branch' => ['type' => 'STRING', 'description' => 'all, old_airport, or wakrah'],
                        'date' => ['type' => 'STRING', 'description' => 'YYYY-MM-DD (optional, defaults to today)'],
                    ],
                ],
            ],
            [
                'name' => 'read_unrecovered_cancellations',
                'description' => 'Read cancelled and no-show appointments from the last N days that still have zero rebooked follow-up appointment, plus trapped revenue QAR.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'days' => ['type' => 'INTEGER', 'description' => 'Lookback window in days (default 14)'],
                    ],
                ],
            ],
            [
                'name' => 'draft_whatsapp_closer_pitch',
                'description' => 'Draft a personalized WhatsApp closer message and wa.me deep link for a specific client/lead (or top_lead).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'client_query' => ['type' => 'STRING', 'description' => 'Client name, phone number, or top_lead'],
                        'angle' => ['type' => 'STRING', 'description' => 'auto, priority_slot, cancellation_winback, or vip_recovery'],
                    ],
                ],
            ],
            [
                'name' => 'read_full_crm_catalog_inventory_finance_and_ecommerce',
                'description' => 'Read Finance Expenses, Tips, Discounts & Net Profit (MTD & per branch), Services Catalog & Combos, Retail Products & Low-Stock Alerts, Ecommerce Orders/Stock, and Legal Tasks.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'scope' => ['type' => 'STRING', 'description' => 'all, finance, services, products, ecommerce, or legal'],
                    ],
                ],
            ],
        ];
    }

    /**
     * Check whether an assistant message already executed an EA Management Inbox write
     * (e.g., citing a real logged `EA Inbox Thread #NNN`, `[Open Thread #NNN]` link, or thread URL).
     */
    public function assistantMessageAlreadyExecutedEaInboxWrite(string $text): bool
    {
        $clean = trim($text);
        if ($clean === '') {
            return false;
        }

        return (bool) preg_match(
            '/(?:EA\s+(?:Management\s+)?Inbox\s+Thread\s*#\d+|\[Open\s+(?:EA\s+(?:Management\s+)?Inbox\s+)?Thread\s*#\d+\]|\/command-center\?[^\s)]*thread=\d+|(?:logged|opened|created|updated|sent|dispatched|routed)\b[^\n]{0,160}\bThread\s*#\d+|\bThread\s*#\d+\b[^\n]{0,60}\b(?:is\s+already\s+logged|has\s+been\s+(?:logged|opened|created|updated|sent)|was\s+(?:logged|opened|created|updated|sent)))/i',
            $clean
        );
    }

    /**
     * Check whether the immediately preceding assistant turn actually asked for confirmation
     * to log/send/open an EA Management Inbox message/thread AND has NOT already executed an EA Inbox write.
     *
     * @param  array<int, array<string, mixed>>  $history
     */
    public function historyHasPendingEaInboxProposal(array $history): bool
    {
        $lastAssistant = $this->getLastAssistantMessageFromHistory($history);
        if ($lastAssistant === '') {
            return false;
        }

        // Never treat an already-executed EA Inbox write confirmation as a pending proposal
        if ($this->assistantMessageAlreadyExecutedEaInboxWrite($lastAssistant)) {
            return false;
        }

        // Must explicitly ask for confirmation (not merely mention "EA Management Inbox" in narrative text)
        $asksForConfirmation = (bool) preg_match(
            '/(?:shall\s+i|should\s+i|want\s+me\s+to|would\s+you\s+like\s+me\s+to|do\s+you\s+want\s+me\s+to|ready\s+(?:for\s+me\s+)?to|please\s+confirm|confirm\s+(?:if\s+you(?:\'d|\s+would)\s+like\s+me\s+to|to\s+(?:log|send|open|post|update|route))|let\s+me\s+know\s+if\s+(?:you(?:\'d|\s+would)\s+like\s+me\s+to|i\s+should)|reply\s+["\']?(?:done|yes|send|approved)["\']?\s+to)\b/i',
            $lastAssistant
        );

        if (! $asksForConfirmation) {
            return false;
        }

        return (bool) preg_match(
            '/(?:ea\s+(?:management\s+)?inbox|(?:log|send|open|post|route|update|dispatch)\s+(?:this|it|that|them|the\s+(?:draft|message|directive|reminder|thread)|a\s+thread))/i',
            $lastAssistant
        );
    }

    /**
     * Check whether a user prompt is a short natural confirmation phrase (e.g., "Done", "Yes", "Send",
     * "Send it", "Log it", "Approved", "Go ahead") without any edit, question, or cancellation intent.
     */
    public function isShortConfirmationPhrase(string $prompt): bool
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $prompt));
        if ($clean === '' || mb_strlen($clean) > 120) {
            return false;
        }

        // Guard against edits, questions, cancellations, or holds (e.g., "Dont set the deadline yet", "Wait, change...")
        if (
            str_contains($clean, '?')
            || preg_match('/\b(don\'t|dont|do\s+not|not\s+yet|wait|hold\s+on|cancel|stop|never\s*mind|no\b|nope|change|edit|revise|remove|instead|actually|without\s+sending|don\'t\s+send)\b/i', $clean)
        ) {
            return false;
        }

        $stripped = trim((string) preg_replace('/[!?.,~👍✅✔👌]+$/u', '', strtolower($clean)));
        if ($stripped === '') {
            return false;
        }

        return (bool) preg_match(
            '/^(?:done|yes|yeah|yep|yup|sure|ok|okay|k|approved|approve|confirm|confirmed|proceed|execute|go|go\s+ahead|go\s+for\s+it|do\s+it|let\'?s\s+do\s+it|send|send\s+it|send\s+that|send\s+this|send\s+them|send\s+now|log|log\s+it|log\s+that|log\s+this|log\s+them|log\s+now|open|open\s+it|open\s+them|route\s+it|route\s+them|post\s+it|fire\s+it|fire\s+them|submit|ship\s+it|sounds\s+good|looks\s+good|good\s+to\s+go|all\s+good|perfect|great|fine)(?:[\s,!.-]+(?:please|pls|thanks|thank\s+you|now|go\s+ahead|do\s+it|send\s+it|log\s+it|open\s+it|and\s+(?:log|send|open|route)\s+(?:it|them|this|now)))*$/i',
            $stripped
        );
    }

    /**
     * Detect a stray confirmation like "Send" or "Done" sent immediately after the assistant
     * already created/logged an EA Management Inbox thread (preventing duplicate writes or Owner fallback).
     *
     * @param  array<int, array<string, mixed>>  $history
     */
    public function isStrayConfirmationAfterExecutedWrite(string $prompt, array $history = []): bool
    {
        if (! $this->isShortConfirmationPhrase($prompt)) {
            return false;
        }

        $lastAssistant = $this->getLastAssistantMessageFromHistory($history);

        return $lastAssistant !== '' && $this->assistantMessageAlreadyExecutedEaInboxWrite($lastAssistant);
    }

    /**
     * Detect whether the current user message is a natural Owner confirmation approving the immediately
     * preceding assistant's proposed EA Management Inbox write action (e.g., "Done", "Yes", "Yep",
     * "Go ahead", "Do it", "Send", "Send it", "Log it", "Approved", "Ok", "Okay", "Proceed").
     *
     * Explicitly rejects revision/edit instructions ("Don't set the deadline yet", "Change...", "Wait...")
     * and already-executed EA Inbox confirmations so drafting edits or stray "Send"/"Done" turns never
     * prematurely or repeatedly write to the DB.
     *
     * @param  array<int, array<string, mixed>>  $history
     */
    public function isOwnerConfirmationTurn(string $prompt, array $history = []): bool
    {
        return $this->historyHasPendingEaInboxProposal($history)
            && $this->isShortConfirmationPhrase($prompt);
    }

    /**
     * Determine whether the owner's prompt explicitly instructs Laleen EA to execute a CRM write action
     * (either via direct imperative instruction or via a natural confirmation like "Done" / "Yes" / "Approved"
     * following a proposed EA Management Inbox directive).
     *
     * @param  array<int, array<string, mixed>>  $history
     */
    public function promptExplicitlyRequestsWriteAction(string $prompt, array $history = []): bool
    {
        $clean = trim($prompt);
        if ($clean === '') {
            return false;
        }

        // Never treat a stray "Send" / "Done" / "Send it" right after an already-logged thread as a new write command
        if ($this->isStrayConfirmationAfterExecutedWrite($clean, $history)) {
            return false;
        }

        // 0. Natural confirmation turn approving the previous assistant turn's EA Management Inbox proposal
        if ($this->isOwnerConfirmationTurn($clean, $history)) {
            return true;
        }

        // Guard against explicit draft/edit requests ("Draft a message for Laden", "Dont set the deadline yet")
        if (preg_match('/^\s*(?:draft|prepare|write\s+a\s+draft|show\s+me\s+a\s+draft|don\'t|dont|do\s+not)\b/i', $clean)) {
            return false;
        }

        // 1. Explicit imperative write verbs targeting EA Inbox threads, directives, tasks, or direct reports
        if (preg_match(
            '/\b(?:open|create|log|send|route|assign|dispatch|fire|post|update|append\s+to)\b[^.!?\n]{0,60}\b(?:thread|ea\s+(?:management|inbox)|inbox|directive|task|ops\s+task|reminder|follow[\s-]?up|escalation|message|alert|note)\b/i',
            $clean
        )) {
            return true;
        }

        // 2. Direct instruction to message/ping/tell/follow up with a named staff member or log a reminder for the Owner
        if (preg_match(
            '/\b(?:message|ping|tell|notify|remind|instruct|chase|escalate\s+to|follow\s+up\s+with|route\s+(?:this|it)\s+to|assign\s+(?:this|it)\s+to|send\s+(?:this|it)\s+to|log\s+(?:this|it)\s+for)\s+(?:laden|ahana|rhea|ayan|minal|shaukat|zoya|areeba|afnan|sundus|me|myself|owner)\b/i',
            $clean
        )) {
            return true;
        }

        // 3. Explicit standalone imperative action phrase ("log it", "send it", "open the thread")
        if (preg_match('/\b(?:log\s+(?:it|them|this)|send\s+(?:it|them|this)|open\s+(?:it|them|this|the\s+thread)|route\s+(?:it|them|this))\b/i', $clean)) {
            return true;
        }

        return false;
    }

    /**
     * Retrieve the most recent assistant/model turn content from chat history.
     *
     * @param  array<int, array<string, mixed>>  $history
     */
    private function getLastAssistantMessageFromHistory(array $history): string
    {
        foreach (array_reverse($history) as $turn) {
            $role = strtolower((string) ($turn['role'] ?? ''));
            if ($role === 'assistant' || $role === 'model') {
                return trim((string) ($turn['content'] ?? $turn['text'] ?? ''));
            }
        }

        return '';
    }

    /**
     * Check whether the Owner explicitly asked NOT to set a deadline in the recent conversation turns
     * (and did not later specify a new concrete deadline).
     *
     * @param  array<int, array<string, mixed>>  $history
     */
    public function historyExplicitlyRequestsNoDeadline(array $history): bool
    {
        $noDeadlineRequested = false;

        foreach (array_slice($history, -8) as $turn) {
            $role = strtolower((string) ($turn['role'] ?? ''));
            $text = trim((string) ($turn['content'] ?? $turn['text'] ?? ''));
            if ($text === '') {
                continue;
            }

            if ($role === 'user') {
                if (preg_match('/\b(?:don\'?t\s+set\s+(?:a|the)?\s*deadline|no\s+deadline|without\s+(?:a|any)?\s*deadline|remove\s+(?:the\s+)?deadline|skip\s+(?:the\s+)?deadline|leave\s+(?:the\s+)?deadline\s+(?:blank|empty|off|out|unset)|no\s+due\s+date)\b/i', $text)) {
                    $noDeadlineRequested = true;
                } elseif (preg_match('/\b(?:set\s+(?:the\s+)?deadline\s+(?:to|for)|deadline\s*(?::|is|to)\s*(?:today|tomorrow|\d)|due\s+(?:today|tomorrow|by\s+\d))\b/i', $text)) {
                    $noDeadlineRequested = false;
                }
            }
        }

        return $noDeadlineRequested;
    }

    /**
     * Deterministically resolve the target staff member, title, latest revised directive body, and
     * deadline preference from the immediately preceding assistant draft + conversation history.
     * Used as a zero-dead-end safety net on confirmed turns if the LLM skips emitting a functionCall.
     *
     * @param  array<int, array<string, mixed>>  $history
     * @return array{staff_name: string, title: string, directive: string, deadline: string, no_deadline: bool, category: string, priority: string}|null
     */
    public function extractPendingEaInboxDraftFromHistory(array $history): ?array
    {
        if (! $this->historyHasPendingEaInboxProposal($history)) {
            return null;
        }

        $lastAssistant = $this->getLastAssistantMessageFromHistory($history);
        if ($lastAssistant === '') {
            return null;
        }

        $knownStaff = [
            'afnan akbar' => 'Afnan Akbar',
            'afnan' => 'Afnan Akbar',
            'owner (afnan akbar)' => 'Afnan Akbar',
            'owner (afnan)' => 'Afnan Akbar',
            'owner' => 'Afnan Akbar',
            'sundus' => 'Sundus',
            'laden khan' => 'Laden Khan',
            'laden' => 'Laden Khan',
            'ahana sharma' => 'Ahana Sharma',
            'ahana' => 'Ahana Sharma',
            'rhea jacob' => 'Rhea Jacob',
            'rhea' => 'Rhea Jacob',
            'ayan' => 'Ayan',
            'minal abid hussain' => 'Minal Abid Hussain',
            'minal' => 'Minal Abid Hussain',
            'shaukat ansari' => 'Shaukat Ansari',
            'shaukat' => 'Shaukat Ansari',
            'areeba' => 'Areeba',
            'zoya' => 'Zoya',
        ];

        $recipientAlt = 'Owner\s*\(Afnan(?:\s+Akbar)?\)|Afnan(?:\s+Akbar)?|Sundus|Laden(?:\s+Khan)?|Ahana(?:\s+Sharma)?|Rhea(?:\s+Jacob)?|Ayan|Minal(?:\s+Abid\s+Hussain)?|Shaukat(?:\s+Ansari)?|Areeba|Zoya';

        $staffName = '';
        // 1. Prefer recipient explicitly named in the confirmation prompt ("Shall I log this in Afnan Akbar's / Laden's EA Management Inbox now?")
        if (preg_match('/(?:log\s+(?:this|it)\s+in|send\s+(?:this|it)\s+to|for|to)\s+\*{0,2}(' . $recipientAlt . ')\*{0,2}(?:\'s)?\s+(?:EA\s+(?:Management\s+)?)?Inbox/i', $lastAssistant, $m)) {
            $staffName = $knownStaff[strtolower(trim($m[1]))] ?? trim($m[1]);
        }

        // 2. Next check explicit Recipient / Owner / To line in the latest draft
        if ($staffName === '' && preg_match('/\*{0,2}(?:Recipient|Owner|To|Assigned\s+To)\*{0,2}\s*:?\s*\*{0,2}(' . $recipientAlt . ')\*{0,2}/i', $lastAssistant, $m)) {
            $staffName = $knownStaff[strtolower(trim($m[1]))] ?? trim($m[1]);
        }

        // 3. Fallback: scan the latest assistant turn then recent user turns for any known recipient name
        if ($staffName === '') {
            $searchBlocks = [$lastAssistant];
            foreach (array_reverse(array_slice($history, -6)) as $turn) {
                $t = trim((string) ($turn['content'] ?? $turn['text'] ?? ''));
                if ($t !== '') {
                    $searchBlocks[] = $t;
                }
            }
            foreach ($searchBlocks as $block) {
                if (preg_match('/\b(' . $recipientAlt . ')\b/i', $block, $m)) {
                    $staffName = $knownStaff[strtolower(trim($m[1]))] ?? trim($m[1]);
                    break;
                }
            }
        }

        if ($staffName === '') {
            return null;
        }

        // Extract latest revised directive body (prefer blockquote or quoted Message/Directive section)
        $directive = '';
        $blockquoteLines = [];
        foreach (preg_split('/\r\n|\r|\n/', $lastAssistant) ?: [] as $line) {
            if (preg_match('/^\s*>\s*(.+)$/', $line, $bm)) {
                $blockquoteLines[] = trim($bm[1]);
            }
        }
        if (! empty($blockquoteLines)) {
            $directive = trim(implode("\n", $blockquoteLines));
            $directive = trim($directive, "\"' ");
        }

        if ($directive === '' && preg_match('/\*{0,2}(?:Message|Directive|Updated\s+Draft|Draft)\*{0,2}\s*:?\s*\n?\s*["“]([^"”]{10,1200})["”]/i', $lastAssistant, $dm)) {
            $directive = trim($dm[1]);
        }

        if ($directive === '' && preg_match('/\*{0,2}(?:Message|Directive)\*{0,2}\s*:\s*([^\n]{10,600})/i', $lastAssistant, $dm)) {
            $directive = trim((string) preg_replace('/^\*{1,2}|\*{1,2}$/', '', trim($dm[1])));
        }

        if ($directive === '') {
            // Strip the trailing confirmation question and use the clean body of the latest assistant draft
            $bodyWithoutAsk = trim((string) preg_replace('/(?:Shall\s+I|Want\s+me\s+to|Would\s+you\s+like\s+me\s+to)[^\n]*$/im', '', $lastAssistant));
            $directive = trim(mb_substr($bodyWithoutAsk !== '' ? $bodyWithoutAsk : $lastAssistant, 0, 900));
        }

        // Extract concise title
        $title = '';
        if (preg_match('/\*{0,2}(?:Title|Subject|Topic|Deliverable)\*{0,2}\s*:\s*\*{0,2}([^\n*]{4,160})\*{0,2}/i', $lastAssistant, $tm)) {
            $title = trim($tm[1]);
        }
        if ($title === '') {
            // Derive a crisp title from the first user request or the directive itself
            $sourceLine = '';
            foreach (array_reverse(array_slice($history, -6)) as $turn) {
                if (strtolower((string) ($turn['role'] ?? '')) === 'user') {
                    $uText = trim((string) ($turn['content'] ?? $turn['text'] ?? ''));
                    if ($uText !== '' && ! preg_match('/^\s*(?:don\'?t\s+set|no\s+deadline|remove\s+(?:the\s+)?deadline)/i', $uText)) {
                        $sourceLine = $uText;
                        break;
                    }
                }
            }
            $base = $sourceLine !== '' ? $sourceLine : $directive;
            $base = trim((string) preg_replace('/^(?:please\s+)?(?:draft|send|log|message|tell|open\s+a\s+thread\s+for)\s+(?:a\s+)?(?:directive\s+|message\s+)?(?:for|to)\s+\w+(?:\s+\w+)?\s*(?:to|about|regarding|:|-)?\s*/i', '', $base));
            $base = trim((string) preg_replace('/[\r\n]+/', ' ', $base));
            $title = $base !== '' ? \Illuminate\Support\Str::limit(ucfirst($base), 120, '') : "Executive Directive for {$staffName}";
        }

        // Respect Owner's deadline preference strictly
        $noDeadline = $this->historyExplicitlyRequestsNoDeadline($history)
            || (bool) preg_match('/\*{0,2}Deadline\*{0,2}\s*:\s*\*{0,2}(?:None|No\s+deadline(?:\s+set|\s+yet)?|TBD|Not\s+set|Omitted|N\/A)\*{0,2}/i', $lastAssistant);

        $deadline = '';
        if (! $noDeadline && preg_match('/\*{0,2}Deadline\*{0,2}\s*:\s*\*{0,2}([^\n*]{3,80})\*{0,2}/i', $lastAssistant, $dlm)) {
            $cand = trim($dlm[1]);
            if (! preg_match('/^(?:none|no\s+deadline|tbd|not\s+set|n\/a|-)/i', $cand)) {
                $deadline = $cand;
            } else {
                $noDeadline = true;
            }
        }

        // Infer category cleanly
        $combined = strtolower($title . ' ' . $directive);
        $category = match (true) {
            str_contains($combined, 'lead') || str_contains($combined, 'follow-up') || str_contains($combined, 'followup') => EaManagementThread::CATEGORY_LEAD_BACKLOG,
            str_contains($combined, 'complaint') || str_contains($combined, 'review') => EaManagementThread::CATEGORY_SLA_BREACH,
            str_contains($combined, 'kpi') || str_contains($combined, 'evaluation') || str_contains($combined, 'qa') => EaManagementThread::CATEGORY_KPI_REVIEW,
            default => EaManagementThread::CATEGORY_OPS_TASK,
        };

        return [
            'staff_name' => $staffName,
            'title' => $title,
            'directive' => $directive,
            'deadline' => $noDeadline ? '' : $deadline,
            'no_deadline' => $noDeadline,
            'category' => $category,
            'priority' => 'high',
        ];
    }

    /**
     * Validate Owner write requests against the Non-KPI Operational Ownership Map, Chain of Command,
     * and HR boundaries BEFORE executing `create_ea_management_thread`.
     *
     * @return array{type: string, recommended_owners: list<string>, tool_message: string, prompt_directive: string}|null
     */
    public function detectWrongOwnerOrHrWriteViolation(
        string $prompt,
        ?string $staffName = null,
        ?string $title = null,
        ?string $directive = null
    ): ?array {
        $text = strtolower(trim(implode(' ', array_filter([$prompt, $title, $directive]))));
        $targetStaff = strtolower(trim((string) ($staffName ?? '')));

        // 1. HR Termination Threat (strictly Owner/HR authority — never issued by EA)
        $hasFiringThreat = (bool) preg_match('/\b(fire\s+(?:them|her|him|areeba|zoya|laden|ahana|rhea|minal|shaukat|ayan)|terminat(?:e|ion)\s+(?:them|her|him|threat)|threaten\s+to\s+fire)\b/i', $text);

        if ($hasFiringThreat) {
            return [
                'type' => 'hr_termination_authority',
                'recommended_owners' => ['Owner (Afnan) / HR'],
                'tool_message' => 'Write action blocked: Laleen EA cannot issue termination/firing threats (strictly Owner/HR authority). Offer to diagnose the live performance gap and queue a tracked CRM Inbox accountability directive for Owner approval instead.',
                'prompt_directive' => 'Politely refuse to issue firing/termination threats (strictly Owner/HR authority). State clearly that you diagnose the live gap, can issue a tracked CRM Inbox directive under our universal reporting chain (Team Member → Laleen EA → Owner Afnan), and queue any reassignment or escalation for Owner approval—ask for confirmation first.',
            ];
        }

        // Determine explicitly named target recipient from either tool arg or prompt ("Open a thread for Ahana...")
        $assignedKey = $targetStaff;
        if ($assignedKey === '' && preg_match('/\b(?:open|create|log|send|assign|message)\b[^.!?\n]{0,35}\b(?:for|to)\s+(ahana|rhea|laden|ayan|minal|shaukat)\b/i', $text, $m) === 1) {
            $assignedKey = strtolower($m[1]);
        }
        if ($assignedKey === '') {
            return null;
        }

        // Owner/Admin self-assigned tasks & personal reminders are always permitted across any company topic
        // (HR firing threats were already blocked above).
        if (
            str_contains($assignedKey, 'afnan')
            || str_contains($assignedKey, 'sundus')
            || in_array($assignedKey, ['owner', 'admin', 'me', 'myself', 'my inbox', 'owner (afnan)', 'owner (afnan akbar)'], true)
        ) {
            return null;
        }

        $isAhana = str_contains($assignedKey, 'ahana');
        $isRhea = str_contains($assignedKey, 'rhea');
        $isLaden = str_contains($assignedKey, 'laden');
        $isAyan = str_contains($assignedKey, 'ayan');
        $isMinal = str_contains($assignedKey, 'minal');
        $isShaukat = str_contains($assignedKey, 'shaukat');

        $mismatches = [];
        $recommendedOwners = [];

        // (a) Legal / Trade License / Baladiya / Permit / QID / Health Card assigned to non-Shaukat
        if (! $isShaukat && preg_match('/\b(trade\s+license|baladiya|commercial\s+registration|civil\s+defense|health\s*card|qid\b|passport\s+renewal|visa\s+renewal|branch\s+permit|legal\s+document)\b/i', $text) === 1) {
            $mismatches[] = 'Legal/compliance renewals (Trade License, permits, QIDs, health cards) belong strictly to **Shaukat Ansari (Legal & Compliance)**';
            $recommendedOwners[] = 'Shaukat Ansari';
        }

        // (b) Cross-branch manager mismatch (Ahana = Old Airport, Rhea = Al Wakrah)
        if ($isAhana && preg_match('/\b(al\s+wakrah|wakrah)\b/i', $text) === 1) {
            $mismatches[] = 'Al Wakrah branch items sit outside Ahana\'s Old Airport scope (Al Wakrah floor ops belong to **Rhea**, and Al Wakrah Trade License belongs to **Shaukat Ansari**)';
            if (! in_array('Shaukat Ansari', $recommendedOwners, true)) {
                $recommendedOwners[] = 'Rhea Jacob';
            }
        }
        if ($isRhea && preg_match('/\bold\s+airport\b/i', $text) === 1) {
            $mismatches[] = 'Old Airport branch items sit outside Rhea\'s Al Wakrah scope (Old Airport floor ops belong to **Ahana**, and legal permits belong to **Shaukat Ansari**)';
            if (! in_array('Shaukat Ansari', $recommendedOwners, true)) {
                $recommendedOwners[] = 'Ahana Sharma';
            }
        }

        // (c) Sales & CS queue / Chat QA / Google Reviews / CRM Offer Workflows assigned to non-Sales owner (e.g. Branch Manager Ahana)
        if (! $isLaden && preg_match('/\b(areeba|zoya|overdue\s+leads?|lead\s+backlog|chat\s+qa|google\s+reviews?|offer\s+workflows?)\b/i', $text) === 1) {
            $mismatches[] = 'Sales & CS lead queues (Areeba/Zoya), Chat QA, Google Reviews, and CRM Offer Readiness sit under **Laden Khan (Sales & CS Coordinator)** rather than branch operations';
            $recommendedOwners[] = 'Laden Khan';
        }

        // (d) Instagram Stories / Content Calendar assigned to Laden
        if ($isLaden && preg_match('/\b(instagram\s+stor(?:y|ies)|story\s+slots?|content\s+calendar|reels?\s+slots?)\b/i', $text) === 1) {
            $mismatches[] = 'Instagram story slots & Content Calendar were removed from Laden\'s scope (owned by **Afnan** for Content Calendar / **Minal** for Social Media Agent duties)';
            $recommendedOwners[] = 'Minal Abid Hussain / Afnan';
        }

        if (! empty($mismatches)) {
            $ownersList = array_values(array_unique($recommendedOwners));
            $joinedReasons = implode('; ', $mismatches);

            return [
                'type' => 'wrong_owner_mismatch',
                'recommended_owners' => $ownersList,
                'tool_message' => "Write action held (Wrong-Owner Mismatch): {$joinedReasons}. Do NOT create a thread for the wrong owner—politely flag the mismatch and queue the reassignment/reroute for Owner approval to: " . implode(', ', $ownersList) . '.',
                'prompt_directive' => "Politely push back on assigning this to the wrong owner ({$assignedKey}): {$joinedReasons}. Do NOT claim any thread was opened or records were automatically rerouted. Clearly queue the recommended CRM Inbox directives for " . implode(' and ', $ownersList) . ' with exact live numbers and ask for Owner confirmation first.',
            ];
        }

        return null;
    }

    /**
     * Calibrate model-appropriate `thinkingConfig` so Gemini 3.x / 4.x reasoning models never
     * default to unconstrained `high` thinking and starve `maxOutputTokens` on long CRM prompts.
     *
     * @return array<string, mixed>|null
     */
    private function buildThinkingConfigForModel(string $candidateModel, bool $isConversationalOnly = false): ?array
    {
        $m = strtolower(trim($candidateModel));
        if ($m === '') {
            return null;
        }

        // Legacy Gemini 2.5 models use integer `thinkingBudget` (non-lite only)
        if (str_contains($m, '2.5')) {
            if (str_contains($m, 'lite')) {
                return null;
            }

            return [
                'thinkingBudget' => $isConversationalOnly ? 0 : 1024,
            ];
        }

        // Current Flash-Lite models (`gemini-3.5-flash-lite`, `gemini-3.1-flash-lite`) support `minimal`..`high`
        if (str_contains($m, 'flash-lite')) {
            return [
                'thinkingLevel' => $isConversationalOnly ? 'minimal' : 'low',
            ];
        }

        // Gemini 4 (`gemini-4-neon`, `gemini-4-hydrogen`, `gemini-4-carbon`) supports `low`, `medium`, `high`, `xhigh`
        // (NEVER `minimal`). Using `low` keeps multi-hop Deep Analysis sharp, fast, and immune to timeout/token starvation.
        if (str_contains($m, 'gemini-4')) {
            return [
                'thinkingLevel' => 'low',
            ];
        }

        // Gemini Helium & Gemini 3.x Flash models (`gemini-helium`, `gemini-3.5-flash`, `gemini-3.6-flash`, `gemini-3.8-flash`)
        if (str_contains($m, 'helium') || str_contains($m, 'gemini-3')) {
            return [
                'thinkingLevel' => $isConversationalOnly ? 'low' : 'medium',
            ];
        }

        return null;
    }

    /**
     * Strip model-specific `thoughtSignature` metadata and `thought` parts when falling back
     * to a different Gemini model mid-loop so Hop 1+ never fails HTTP 400 on a foreign signature.
     *
     * @param  array<int, array<string, mixed>>  $contents
     * @return array<int, array<string, mixed>>
     */
    private function stripForeignThoughtMetadataForFallback(array $contents): array
    {
        return array_map(static function (array $turn): array {
            if (($turn['role'] ?? '') !== 'model' || ! is_array($turn['parts'] ?? null)) {
                return $turn;
            }

            $cleanParts = [];
            foreach ($turn['parts'] as $part) {
                if (! is_array($part) || ! empty($part['thought'])) {
                    continue;
                }
                unset($part['thoughtSignature']);
                $cleanParts[] = $part;
            }

            if (! empty($cleanParts)) {
                $turn['parts'] = $cleanParts;
            }

            return $turn;
        }, $contents);
    }

    /**
     * Run the Gemini generateContent text/multimodal vision request and handle read-only functionCall hops.
     * Older turns remain text-only (never re-sending heavy base64 blobs from previous turns).
     *
     * @param  array<int, array<string, mixed>>  $imageAttachments
     */
    private function runGeminiConversationLoop(
        string $apiKey,
        string $model,
        string $mode,
        string $prompt,
        array $history,
        array $telemetry,
        array $preloadedToolContext,
        array &$toolsUsed,
        ?User $actor = null,
        ?int $currentThreadId = null,
        array $imageAttachments = [],
        string &$resolvedModel = '',
        ?string &$diagnosticError = null
    ): string {
        $contents = [];

        // Guard against failed turns or dangling unanswered user messages in history hijacking the new prompt
        $cleanHistory = [];
        foreach (array_slice($history, -8) as $turn) {
            if (! is_array($turn) || ! empty($turn['failed']) || ! empty($turn['metadata']['failed'])) {
                continue;
            }
            $role = ($turn['role'] ?? 'user') === 'assistant' || ($turn['role'] ?? '') === 'model' ? 'model' : 'user';
            $text = trim((string) ($turn['content'] ?? $turn['text'] ?? ''));
            if ($text !== '') {
                $cleanHistory[] = [
                    'role' => $role,
                    'parts' => [['text' => $text]],
                ];
            }
        }
        // Drop any trailing orphaned `user` message(s) lacking a paired model reply so consecutive user turns never hijack the new prompt
        while (! empty($cleanHistory) && ($cleanHistory[count($cleanHistory) - 1]['role'] ?? '') === 'user') {
            array_pop($cleanHistory);
        }
        $contents = $cleanHistory;

        $currentUserParts = [
            ['text' => $prompt !== '' ? $prompt : EaChatThreadService::DEFAULT_IMAGE_PROMPT],
        ];
        if (! empty($imageAttachments)) {
            foreach (EaChatThreadService::buildGeminiInlineImageParts($imageAttachments) as $inlinePart) {
                $currentUserParts[] = $inlinePart;
            }
        }

        $contents[] = [
            'role' => 'user',
            'parts' => $currentUserParts,
        ];

        $isOwnerConfirmationTurn = $this->isOwnerConfirmationTurn($prompt, $history);
        $isConversationalOnly = ! $isOwnerConfirmationTurn && empty($imageAttachments) && $this->isPureConversationalGreeting($prompt);
        $allowWriteTools = ! $isConversationalOnly && $this->promptExplicitlyRequestsWriteAction($prompt, $history);
        $writeGuardViolation = $allowWriteTools ? $this->detectWrongOwnerOrHrWriteViolation($prompt) : null;
        if ($writeGuardViolation !== null) {
            $allowWriteTools = false;
        }
        $writeToolNames = ['create_ea_management_thread', 'update_ea_thread'];
        $historyRequestsNoDeadline = $this->historyExplicitlyRequestsNoDeadline($history);

        $systemInstruction = $this->buildSystemInstruction(
            $telemetry,
            $preloadedToolContext,
            $mode,
            null,
            $actor,
            $allowWriteTools,
            $writeGuardViolation,
            $currentThreadId,
            $isOwnerConfirmationTurn
        );
        $needsDirectoryLookupTool = (bool) preg_match('/(?:\+?\d{5,}|search|lookup|find\s+client|find\s+customer|staff\s+[a-z]+)/i', $prompt);
        $maxHops = $isConversationalOnly ? 1 : 4;
        $createdTaskIds = [];
        $createdThreadIds = [];
        $existingOpenThreadIds = array_values(array_filter(array_map(
            static fn (array $item): int => (int) ($item['id'] ?? 0),
            (array) ($telemetry['ops_actions']['top_pending_items'] ?? [])
        )));

        // ALWAYS wire the EA Management Inbox write tools in Deep Analysis (never stripped behind
        // an exact-phrase regex). Runtime server-side Owner confirmation gating below ensures no DB
        // write executes until the Owner explicitly requests or confirms it.
        $allowedProdTools = [
            'create_ea_management_thread',
            'update_ea_thread',
            'read_team_roster_and_kpis',
            'read_staff_upsells_and_evaluations',
            'read_branch_complaints_and_evals',
            'read_social_leads',
            'read_ad_leads',
            'read_ad_campaign_metrics',
            'read_finance_and_eod',
            'read_bookings_and_calendar',
            'read_daily_attendance_and_upsells',
            'read_offers_and_services',
            'read_retention_and_cancellations',
            'read_rituals_ecommerce',
            'read_content_schedule',
            'read_lead_queue_details',
            'read_branch_stock',
            'read_shift_schedules',
            'read_legal_tasks',
            'read_expiring_documents',
            'read_historical_kpis_and_qa',
        ];
        if ($needsDirectoryLookupTool) {
            $allowedProdTools[] = 'lookup_client_or_staff';
        }

        $allDecls = $this->geminiFunctionDeclarations();
        if (app()->runningUnitTests()) {
            $filteredDecls = $writeGuardViolation !== null
                ? array_values(array_filter(
                    $allDecls,
                    fn (array $decl) => ! in_array($decl['name'], $writeToolNames, true)
                ))
                : $allDecls;
        } else {
            $filteredDecls = array_values(array_filter(
                $allDecls,
                fn (array $decl) => in_array($decl['name'], $allowedProdTools, true)
                    && ($writeGuardViolation === null || ! in_array($decl['name'], $writeToolNames, true))
            ));
        }

        $declaredTools = [
            [
                'functionDeclarations' => $filteredDecls,
            ],
        ];

        $verifySsl = (bool) config('services.gemini.verify_ssl', true);
        $activeHopModel = null;
        $attemptErrors = [];

        for ($hop = 0; $hop < $maxHops; $hop++) {
            // Allocate generous combined output + thinking token headroom (8192) so thinking tokens
            // never exhaust `maxOutputTokens` and leave 0 visible characters (`finishReason: MAX_TOKENS`).
            $generationConfig = [
                'temperature' => $isConversationalOnly ? 0.5 : 0.3,
                'maxOutputTokens' => $isConversationalOnly ? 2048 : 8192,
            ];

            $payload = [
                'systemInstruction' => [
                    'parts' => [['text' => $systemInstruction]],
                ],
                'contents' => $contents,
                'generationConfig' => $generationConfig,
                // Always keep `tools` declared across all hops (Gemini returns HTTP 400 if
                // `contents` contains functionCall/functionResponse parts without `tools`).
                'tools' => $declaredTools,
            ];

            if ($isConversationalOnly || $hop >= $maxHops - 1) {
                $payload['toolConfig'] = [
                    'functionCallingConfig' => ['mode' => 'NONE'],
                ];
            }

            $configuredFallbacks = config('services.gemini.command_fallback_models');
            if (is_array($configuredFallbacks) && ! empty($configuredFallbacks)) {
                $baseModels = array_values(array_unique(array_merge([$model], $configuredFallbacks)));
            } elseif (! app()->runningUnitTests()) {
                $baseModels = array_values(array_unique(array_merge([$model], [
                    'gemini-4-neon',
                    'gemini-helium',
                    'gemini-3.5-flash-lite',
                ])));
            } else {
                $baseModels = [$model];
            }

            // On Hop 1+, prioritize the exact model that generated the Hop 0 thoughtSignature first
            $modelsToTry = ($activeHopModel !== null && in_array($activeHopModel, $baseModels, true))
                ? array_values(array_unique(array_merge([$activeHopModel], $baseModels)))
                : $baseModels;

            $timeoutSeconds = $isConversationalOnly
                ? self::GEMINI_CONVERSATIONAL_TIMEOUT_SECONDS
                : self::GEMINI_DEEP_TIMEOUT_SECONDS;
            $response = null;
            $parts = [];
            $hopSucceededModel = null;

            // Execute up to (1 + GEMINI_TRANSIENT_MAX_RETRIES) passes across candidate models:
            // Pass 0 tries primary -> fallbacks immediately; if all candidates fail and at least one
            // failure was transient (5xx / connection / timeout), back off briefly (1.5s) and retry once.
            $maxPasses = 1 + self::GEMINI_TRANSIENT_MAX_RETRIES;
            for ($pass = 0; $pass < $maxPasses; $pass++) {
                $sawTransientErrorInPass = false;

                foreach ($modelsToTry as $candidateModel) {
                    $rpdKey = 'cc_text_rpd_' . $candidateModel . '_' . now()->toDateString();
                    if (! app()->runningUnitTests() && $this->safeCacheGet($rpdKey)) {
                        $attemptErrors[] = [
                            'model' => $candidateModel,
                            'hop' => $hop,
                            'pass' => $pass,
                            'reason' => 'skipped_rpd_cooldown',
                        ];
                        continue;
                    }

                    $candidatePayload = $payload;
                    if ($activeHopModel !== null && $candidateModel !== $activeHopModel) {
                        $candidatePayload['contents'] = $this->stripForeignThoughtMetadataForFallback($candidatePayload['contents']);
                    }

                    $thinkingConfig = $this->buildThinkingConfigForModel($candidateModel, $isConversationalOnly);
                    if ($thinkingConfig !== null) {
                        $candidatePayload['generationConfig']['thinkingConfig'] = $thinkingConfig;
                    }

                    $candidateEndpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$candidateModel}:generateContent?key={$apiKey}";

                    try {
                        $response = Http::connectTimeout(self::GEMINI_CONNECT_TIMEOUT_SECONDS)
                            ->timeout($timeoutSeconds)
                            ->acceptJson()
                            ->when(! $verifySsl || app()->environment('local'), fn ($h) => $h->withoutVerifying())
                            ->post($candidateEndpoint, $candidatePayload);
                    } catch (\Throwable $e) {
                        $sawTransientErrorInPass = true;
                        $errMsg = $e->getMessage();
                        $isTimeout = stripos($errMsg, 'timed out') !== false || stripos($errMsg, 'cURL error 28') !== false;
                        $diagnosticError = $isTimeout
                            ? "Error: Gemini Timeout ({$timeoutSeconds}s on {$candidateModel})"
                            : 'Error: Gemini Connection — ' . \Illuminate\Support\Str::limit($errMsg, 110);
                        $attemptErrors[] = [
                            'model' => $candidateModel,
                            'hop' => $hop,
                            'pass' => $pass,
                            'exception' => $e::class,
                            'error' => mb_substr($errMsg, 0, 300),
                        ];
                        Log::warning('Command Center candidate Gemini model request failed; trying next fallback model.', [
                            'model' => $candidateModel,
                            'mode' => $mode,
                            'hop' => $hop,
                            'pass' => $pass,
                            'images_count' => count($imageAttachments),
                            'timeout_seconds' => $timeoutSeconds,
                            'exception' => $e::class,
                            'error' => $errMsg,
                        ]);
                        $response = null;
                        continue;
                    }

                    if ($response->status() === 429) {
                        $apiErr429 = trim((string) data_get($response->json(), 'error.message', 'Rate limit exceeded'));
                        $diagnosticError = 'Error: Gemini 429 — ' . \Illuminate\Support\Str::limit($apiErr429, 110);
                        $bodySnippet = mb_substr((string) $response->body(), 0, 400);
                        $attemptErrors[] = [
                            'model' => $candidateModel,
                            'hop' => $hop,
                            'pass' => $pass,
                            'status' => 429,
                            'error' => $bodySnippet,
                        ];
                        Log::warning('Command Center candidate Gemini model hit HTTP 429 rate limit; trying next fallback model.', [
                            'model' => $candidateModel,
                            'mode' => $mode,
                            'hop' => $hop,
                            'pass' => $pass,
                            'images_count' => count($imageAttachments),
                            'status' => 429,
                            'error_snippet' => $bodySnippet,
                        ]);
                        if (! app()->runningUnitTests() && str_contains(strtolower($response->body()), 'per day')) {
                            $this->safeCachePut($rpdKey, true, 3600);
                        }
                        continue;
                    }

                    if ($response->successful()) {
                        $json = $response->json();
                        $candidateParts = data_get($json, 'candidates.0.content.parts', []);
                        if (is_array($candidateParts) && ! empty($candidateParts)) {
                            $hasUsableOutput = false;
                            foreach ($candidateParts as $cp) {
                                if (! empty($cp['functionCall']['name'])) {
                                    $hasUsableOutput = true;
                                    break;
                                }
                                if (empty($cp['thought']) && isset($cp['text']) && trim((string) $cp['text']) !== '') {
                                    $hasUsableOutput = true;
                                    break;
                                }
                            }
                            if ($hasUsableOutput) {
                                $parts = $candidateParts;
                                $hopSucceededModel = $candidateModel;
                                $diagnosticError = null;
                                break;
                            }
                        }

                        // HTTP 200 returned without usable text or tool call (e.g. MAX_TOKENS thought starvation or safety block)
                        $finishReason = (string) data_get($json, 'candidates.0.finishReason', 'UNKNOWN');
                        $blockReason = (string) data_get($json, 'promptFeedback.blockReason', '');
                        $thoughtsTokens = (int) data_get($json, 'usageMetadata.thoughtsTokenCount', 0);
                        $candidatesTokens = (int) data_get($json, 'usageMetadata.candidatesTokenCount', 0);
                        $promptTokens = (int) data_get($json, 'usageMetadata.promptTokenCount', 0);
                        $diagnosticError = 'Error: Gemini 200 (' . ($blockReason !== '' ? $blockReason : $finishReason) . ' · 0 output text)';

                        $attemptErrors[] = [
                            'model' => $candidateModel,
                            'hop' => $hop,
                            'pass' => $pass,
                            'status' => 200,
                            'finish_reason' => $finishReason,
                            'block_reason' => $blockReason,
                            'thoughts_tokens' => $thoughtsTokens,
                            'candidates_tokens' => $candidatesTokens,
                        ];

                        Log::warning('Command Center candidate Gemini model returned HTTP 200 with no usable output; trying next fallback model.', [
                            'model' => $candidateModel,
                            'mode' => $mode,
                            'hop' => $hop,
                            'pass' => $pass,
                            'images_count' => count($imageAttachments),
                            'status' => 200,
                            'finish_reason' => $finishReason,
                            'block_reason' => $blockReason,
                            'prompt_tokens' => $promptTokens,
                            'thoughts_tokens' => $thoughtsTokens,
                            'candidates_tokens' => $candidatesTokens,
                            'parts_count' => is_array($candidateParts) ? count($candidateParts) : 0,
                        ]);
                    } else {
                        if ($response->serverError() || $response->status() === 408) {
                            $sawTransientErrorInPass = true;
                        }
                        $apiErrMessage = trim((string) data_get($response->json(), 'error.message', ''));
                        $bodySnippet = mb_substr((string) $response->body(), 0, 600);
                        $diagnosticError = 'Error: Gemini ' . $response->status()
                            . ($apiErrMessage !== '' ? ' — ' . \Illuminate\Support\Str::limit($apiErrMessage, 110) : '');
                        $attemptErrors[] = [
                            'model' => $candidateModel,
                            'hop' => $hop,
                            'pass' => $pass,
                            'status' => $response->status(),
                            'error' => $apiErrMessage !== '' ? $apiErrMessage : $bodySnippet,
                        ];
                        Log::warning('Command Center candidate Gemini model returned non-2xx; trying next fallback model.', [
                            'model' => $candidateModel,
                            'mode' => $mode,
                            'hop' => $hop,
                            'pass' => $pass,
                            'images_count' => count($imageAttachments),
                            'status' => $response->status(),
                            'api_error' => $apiErrMessage !== '' ? $apiErrMessage : null,
                            'error_snippet' => $bodySnippet,
                        ]);
                    }
                }

                if (! empty($parts)) {
                    break;
                }

                if ($sawTransientErrorInPass && $pass < $maxPasses - 1) {
                    Log::info('Command Center transient Gemini failure detected; performing 1-time automatic retry after backoff.', [
                        'mode' => $mode,
                        'hop' => $hop,
                        'pass' => $pass,
                        'models' => $modelsToTry,
                    ]);
                    if (! app()->runningUnitTests()) {
                        usleep(self::GEMINI_RETRY_BACKOFF_MICROSECONDS);
                    }
                    continue;
                }

                break;
            }

            if (! $response || ! $response->successful() || empty($parts)) {
                Log::error('Command Center Gemini Deep Analysis exhausted all candidate models; activating live CRM fallback.', [
                    'mode' => $mode,
                    'primary_model' => $model,
                    'hop' => $hop,
                    'prompt_preview' => mb_substr($prompt, 0, 120),
                    'attempts' => $attemptErrors,
                ]);
                break;
            }

            if ($hopSucceededModel !== null) {
                $activeHopModel = $hopSucceededModel;
                $resolvedModel = $hopSucceededModel;
            }

            $functionCalls = [];
            $textFragments = [];

            foreach ($parts as $part) {
                if (!empty($part['functionCall']['name'])) {
                    $functionCalls[] = $part['functionCall'];
                }
                if (empty($part['thought']) && isset($part['text']) && trim((string) $part['text']) !== '') {
                    $textFragments[] = trim((string) $part['text']);
                }
            }

            if (empty($functionCalls)) {
                // Zero-Dead-End Confirmation Safety Net:
                // If the Owner just confirmed a pending EA Management Inbox proposal (e.g., "Done", "Yes", "Approved")
                // and the model answered with plain text without invoking the write tool, resolve the latest revised
                // draft from conversation history and execute the DB write cleanly right now.
                if ($isOwnerConfirmationTurn && $allowWriteTools && empty($createdThreadIds)) {
                    $pendingDraft = $this->extractPendingEaInboxDraftFromHistory($history);
                    if ($pendingDraft !== null) {
                        $draftViolation = $this->detectWrongOwnerOrHrWriteViolation(
                            prompt: '',
                            staffName: $pendingDraft['staff_name'],
                            title: $pendingDraft['title'],
                            directive: $pendingDraft['directive']
                        );
                        if ($draftViolation === null) {
                            $execResult = $this->create_ea_management_thread(
                                staffName: $pendingDraft['staff_name'],
                                title: $pendingDraft['title'],
                                directive: $pendingDraft['directive'],
                                deadline: $pendingDraft['deadline'],
                                category: $pendingDraft['category'],
                                priority: $pendingDraft['priority'],
                                noDeadline: $pendingDraft['no_deadline']
                            );

                            if (! empty($execResult['ok']) && ! empty($execResult['thread_id'])) {
                                $tid = (int) $execResult['thread_id'];
                                $createdThreadIds[] = $tid;
                                $toolsUsed[] = 'create_ea_management_thread';
                                $staffLabel = (string) ($execResult['thread']['staff_name'] ?? $pendingDraft['staff_name']);
                                $dueLabel = (string) ($execResult['thread']['due_label'] ?? ($pendingDraft['no_deadline'] ? 'No deadline set' : ''));
                                $threadUrl = (string) ($execResult['thread_url'] ?? "/command-center?tab=oversight&thread={$tid}");
                                $dueText = $dueLabel !== '' ? " · **Deadline:** {$dueLabel}" : '';

                                return "Done — logged in **{$staffLabel}**'s EA Management Inbox as **EA Inbox Thread #{$tid}**{$dueText}.\n\n- **Title:** {$pendingDraft['title']}\n- **Link:** [Open EA Inbox Thread #{$tid}]({$threadUrl})";
                            }
                        }
                    }
                }

                return $this->sanitizeExecutiveReply(
                    trim(implode("\n\n", $textFragments)),
                    $createdTaskIds,
                    $createdThreadIds,
                    $existingOpenThreadIds
                );
            }

            // Preserve empty `functionCall.args` as a JSON object (`{}`) rather than a PHP empty list (`[]`),
            // otherwise Gemini's Protobuf JSON parser rejects Hop 1 with HTTP 400 (`cannot start list`).
            $normalizedModelParts = array_map(static function (array $part): array {
                if (isset($part['functionCall']) && is_array($part['functionCall'])) {
                    $args = $part['functionCall']['args'] ?? [];
                    if (! is_array($args) || empty($args)) {
                        $part['functionCall']['args'] = new \stdClass();
                    }
                }

                return $part;
            }, $parts);

            $contents[] = [
                'role' => 'model',
                'parts' => $normalizedModelParts,
            ];

            $responseParts = [];
            foreach ($functionCalls as $call) {
                $fnName = (string) $call['name'];
                $fnArgs = is_array($call['args'] ?? null) ? $call['args'] : [];

                // Hard runtime guard: never execute write tools before Owner confirmation
                if (! $allowWriteTools && in_array($fnName, $writeToolNames, true)) {
                    $toolOutput = [
                        'ok' => false,
                        'requires_owner_confirmation' => true,
                        'message' => 'Write action held: the owner has not explicitly requested or confirmed opening/updating an EA Management Inbox thread yet. Present the proposed draft and ask for confirmation first.',
                    ];
                } else {
                    // Honor Owner's explicit no-deadline edit from conversation history if model forgot `no_deadline`
                    if (
                        $fnName === 'create_ea_management_thread'
                        && $historyRequestsNoDeadline
                        && empty($fnArgs['no_deadline'])
                    ) {
                        $fnArgs['no_deadline'] = true;
                        $fnArgs['deadline'] = '';
                    }

                    $toolsUsed[] = $fnName;
                    $toolOutput = $this->executeTool($fnName, $fnArgs);

                    if (in_array($fnName, ['create_ea_management_thread', 'update_ea_thread'], true) && ! empty($toolOutput['thread_id'])) {
                        $createdThreadIds[] = (int) $toolOutput['thread_id'];
                    }
                }

                $responseParts[] = [
                    'functionResponse' => [
                        'name' => $fnName,
                        'response' => [
                            'result' => $toolOutput,
                        ],
                    ],
                ];
            }

            $contents[] = [
                'role' => 'user',
                'parts' => $responseParts,
            ];
        }

        return '';
    }

    /**
     * Post-response executive integrity & formatting guard:
     *  1. Repairs any dangling `Ops Task #` or `EA Inbox Thread #` placeholder.
     *  2. Hard anti-fabrication guard: when NO write tool created/updated a thread during this turn
     *     (`$createdThreadIds` is empty), strips/rewrites fabricated thread IDs (`EA Inbox Thread #153`)
     *     and false past-tense claims ("I have opened/logged/routed...") into honest approval-pending phrasing.
     *  3. Plain-English sanitizer: strips raw DB table names (`kpi_chat_evaluations`, etc.) and LaTeX (`$\ge$`).
     *
     * @param  list<int>  $createdTaskIds
     * @param  list<int>  $createdThreadIds
     */
    public function sanitizeExecutiveReply(
        string $reply,
        array $createdTaskIds = [],
        array $createdThreadIds = [],
        array $existingOpenThreadIds = []
    ): string {
        $cleaned = $this->sanitizeBrokenTaskPlaceholders($reply, $createdTaskIds, $createdThreadIds);
        if ($cleaned === '') {
            return '';
        }

        // 1. Unconditional hard anti-fabrication guard whenever ZERO write actions executed on this turn
        if (empty($createdThreadIds)) {
            $hadFabricatedAction = false;

            // Remove bullet lines advertising a fabricated newly-created thread:
            // e.g. "• **EA Inbox Thread #153** | Laden Khan | ..." OR "* **EA Inbox Thread Logged:** **Thread #161** assigned to **Laden Khan**"
            $cleaned = (string) preg_replace_callback(
                '/^[ \t]*[•\-\*][ \t]*\*{0,2}(?:(?:EA\s+(?:Management\s+)?Inbox\s+)?Thread(?:\s+Logged)?:?\*{0,2}\s*\*{0,2}(?:EA\s+(?:Management\s+)?Inbox\s+)?Thread\s*#\d+|(?:EA\s+(?:Management\s+)?Inbox\s+)?Thread\s*#\d+\*{0,2}\s*\|)[^\n]*$/imu',
                static function () use (&$hadFabricatedAction): string {
                    $hadFabricatedAction = true;

                    return '';
                },
                $cleaned
            );

            // Rewrite sentences falsely claiming a thread/directive was already opened/logged/routed/sent
            $falseActionPatterns = [
                '/\b(?:Instead,\s+)?I(?:\'ve|\s+have)\s+(?:already\s+|formally\s+|immediately\s+)?(?:opened|logged|created|routed|sent|dispatched|filed)\s+(?:and\s+(?:routed|logged|sent)\s+)?(?:this\s+(?:into|pipeline\s+crisis\s+to)\s+|an?\s+(?:urgent\s+|tracked\s+)?(?:CRM\s+)?(?:EA\s+(?:Management\s+)?Inbox\s+)?(?:thread|directive|recovery\s+directive|escalation|task)[^.!?\n]*|[^.!?\n]{0,140}\b(?:EA\s+(?:Management\s+)?Inbox|Thread\s*#\d+)\b[^.!?\n]*)[.!?]?/i',
                '/\bI(?:\'ve|\s+have)\s+queued\s+(?:an?\s+urgent\s+)?directive\s+via\s+\*{0,2}EA\s+(?:Management\s+)?Inbox\s+Thread\s*#\d+\*{0,2}[^.!?\n]*[.!?]?/i',
                '/\b(?:logged|opened|routed)\s+(?:this\s+into\s+|as\s+)?\*{0,2}(?:EA\s+(?:Management\s+)?Inbox\s+)?Thread\s*#\d+\*{0,2}/i',
            ];

            foreach ($falseActionPatterns as $pat) {
                $cleaned = (string) preg_replace_callback(
                    $pat,
                    static function () use (&$hadFabricatedAction): string {
                        $hadFabricatedAction = true;

                        return 'I have this directive ready to log in their EA Management Inbox upon your approval — shall I send it now?';
                    },
                    $cleaned
                );
            }

            // Unconditionally neutralize ANY remaining hallucinated `Thread #NNN` ID not present in real open threads
            $cleaned = (string) preg_replace_callback(
                '/\*{0,2}(?:EA\s+(?:Management\s+)?Inbox\s+)?Thread\s*#(\d+)\*{0,2}/i',
                static function (array $m) use ($existingOpenThreadIds, &$hadFabricatedAction): string {
                    $num = (int) $m[1];
                    if (in_array($num, $existingOpenThreadIds, true)) {
                        return $m[0];
                    }
                    $hadFabricatedAction = true;

                    return 'a pending EA Management Inbox thread (awaiting your approval)';
                },
                $cleaned
            );

            if ($hadFabricatedAction) {
                // Clean up any leftover orphan header or double-prompting
                $cleaned = (string) preg_replace('/\*{0,2}Action\s+Taken:\*{0,2}\s*/i', '**Recommended Action (Pending Your Approval):** ', $cleaned);
                $cleaned = (string) preg_replace('/(\bshall\s+I\s+send\s+it\s+now\?\s*){2,}/i', 'shall I send it now?', $cleaned);
            }
        }

        // 2. Plain-English sanitizer: remove raw LaTeX math syntax and raw snake_case DB table names
        $latexMap = [
            '/\$\\\\ge(?:q)?\$/i' => '≥',
            '/\$\\\\le(?:q)?\$/i' => '≤',
            '/\$\\\\approx\$/i' => '~',
            '/\$\\\\times\$/i' => '×',
            '/\$\\\\?%\$/i' => '%',
            '/\$(>=|≥)\$/u' => '≥',
            '/\$(<=|≤)\$/u' => '≤',
        ];
        foreach ($latexMap as $pattern => $replacement) {
            $cleaned = (string) preg_replace($pattern, $replacement, $cleaned);
        }

        $tableReplacements = [
            '/\s*\(`?(?:kpi_chat_evaluations|social_media_dm_spot_checks|ea_management_threads|daily_branch_closes|ad_campaign_metrics|staff_documents|legal_documents|agent_shift_logs|branch_evaluations|stock_weeks|stock_week_entries|monthly_offers|ad_lead_entries|ecommerce_abandoned_checkouts|staff_complaints|legal_tasks)`?\)/i' => '',
            '/`kpi_chat_evaluations`|\bkpi_chat_evaluations\b/i' => 'Chat QA evaluations',
            '/`social_media_dm_spot_checks`|\bsocial_media_dm_spot_checks\b/i' => 'Social Media DM spot checks',
            '/`ea_management_threads`|\bea_management_threads\b/i' => 'EA Management Inbox',
            '/`daily_branch_closes`|\bdaily_branch_closes\b/i' => 'Blind EOD Close',
            '/`finance_and_eod`|\bfinance_and_eod\b/i' => 'Finance & Blind EOD',
            '/`ad_campaign_metrics`|\bad_campaign_metrics\b/i' => 'Meta Ads campaign metrics',
            '/`staff_documents`|\bstaff_documents\b/i' => 'Staff Documents',
            '/`legal_documents`|\blegal_documents\b/i' => 'Legal Documents',
            '/`agent_shift_logs`|\bagent_shift_logs\b/i' => 'remote agent shift logs',
            '/`branch_evaluations`|\bbranch_evaluations\b/i' => 'Branch Evaluations',
            '/\bBlended\s+Cpl\b/' => 'Blended CPL',
            '/\bCpl\b/' => 'CPL',
            '/\bRoas\b/' => 'ROAS',
        ];
        foreach ($tableReplacements as $pattern => $replacement) {
            $cleaned = (string) preg_replace($pattern, $replacement, $cleaned);
        }

        $cleaned = (string) preg_replace('/\n{3,}/', "\n\n", $cleaned);

        return trim($cleaned);
    }

    /**
     * Guard against any dangling placeholder like "Ops Task ID #" or "EA Inbox Thread #" without digits.
     *
     * @param  list<int>  $createdTaskIds
     * @param  list<int>  $createdThreadIds
     */
    public function sanitizeBrokenTaskPlaceholders(string $reply, array $createdTaskIds = [], array $createdThreadIds = []): string
    {
        if ($reply === '') {
            return '';
        }

        $idx = 0;
        $cleaned = (string) preg_replace_callback(
            '/\b(Ops\s+Task(?:\s+ID)?)\s*#(?!\d)/i',
            static function (array $m) use ($createdTaskIds, &$idx): string {
                if (isset($createdTaskIds[$idx])) {
                    $realId = $createdTaskIds[$idx++];

                    return 'Ops Task #' . $realId;
                }

                return 'Ops Task';
            },
            $reply
        );

        $tIdx = 0;

        return (string) preg_replace_callback(
            '/\b((?:EA\s+(?:Management|Inbox)\s+)?Thread(?:\s+ID)?)\s*#(?!\d)/i',
            static function (array $m) use ($createdThreadIds, &$tIdx): string {
                if (isset($createdThreadIds[$tIdx])) {
                    $realId = $createdThreadIds[$tIdx++];

                    return 'EA Inbox Thread #' . $realId;
                }

                return 'EA Inbox Thread';
            },
            $cleaned
        );
    }

    /**
     * Safely execute a preloaded read tool without allowing an individual module query error
     * to crash the entire Assistant Chat turn.
     */
    private function safePreloadTool(string $toolName, callable $callback): array
    {
        try {
            $res = $callback();

            return is_array($res) ? $res : ['ok' => true, 'data' => $res];
        } catch (\Throwable $e) {
            Log::error('Command Center preloaded EA tool threw an exception; continuing turn with structured tool error.', [
                'tool' => $toolName,
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'tool' => $toolName,
                'error' => true,
                'exception' => class_basename($e),
                'message' => 'Temporarily unable to preload ' . (self::TOOL_LABELS[$toolName] ?? $toolName) . ' (' . class_basename($e) . ').',
            ];
        }
    }

    /**
     * Pre-inspect relevant read-only tools based on the prompt keywords using the cached
     * telemetry snapshot so zero duplicate DB queries run during a turn.
     */
    private function preloadRelevantToolsForPrompt(string $prompt, array &$toolsUsed, array $telemetry = []): array
    {
        if ($this->isPureConversationalGreeting($prompt)) {
            return [];
        }

        $q = strtolower($prompt);
        $context = [];

        if ($q === '' || str_contains($q, 'morning') || str_contains($q, 'brief') || str_contains($q, 'executive') || str_contains($q, 'overview') || str_contains($q, 'summary')) {
            $toolsUsed[] = 'read_revenue_and_bookings';
            $toolsUsed[] = 'read_leads_and_money_brief';
            $context['revenue'] = $telemetry['revenue'] ?? $this->safePreloadTool('read_revenue_and_bookings', fn () => $this->read_revenue_and_bookings('all', 'today'));
            $context['leads'] = $telemetry['leads'] ?? $this->safePreloadTool('read_leads_and_money_brief', fn () => $this->read_leads_and_money_brief());
        }

        if (str_contains($q, 'ops') || str_contains($q, 'pending action') || str_contains($q, 'pending ops') || str_contains($q, 'tracker') || str_contains($q, 'action item') || str_contains($q, 'deadline')) {
            $toolsUsed[] = 'read_ops_actions';
            $context['ops_actions'] = $telemetry['ops_actions'] ?? $this->safePreloadTool('read_ops_actions', fn () => $this->read_ops_actions());
        }

        if (str_contains($q, 'cash') || str_contains($q, 'revenue') || str_contains($q, 'airport') || str_contains($q, 'wakrah') || str_contains($q, 'booking') || str_contains($q, 'sale') || str_contains($q, 'branch')) {
            $toolsUsed[] = 'read_revenue_and_bookings';
            $context['revenue'] = $telemetry['revenue'] ?? $this->safePreloadTool('read_revenue_and_bookings', fn () => $this->read_revenue_and_bookings('all', 'today'));
        }

        if (
            str_contains($q, 'lead') || str_contains($q, 'agent') || str_contains($q, 'reception') ||
            str_contains($q, 'follow-up') || str_contains($q, 'followup') || str_contains($q, 'pipeline') ||
            str_contains($q, 'overdue') || str_contains($q, 'conversion')
        ) {
            $toolsUsed[] = 'read_leads_and_money_brief';
            $context['leads'] = $telemetry['leads'] ?? $this->safePreloadTool('read_leads_and_money_brief', fn () => $this->read_leads_and_money_brief());
        }

        if (str_contains($q, 'retention') || str_contains($q, 'refill') || str_contains($q, 'vip') || str_contains($q, 'package') || str_contains($q, 'churn') || str_contains($q, 'cancel') || str_contains($q, 'no-show') || str_contains($q, 'no show') || str_contains($q, 'noshow') || str_contains($q, 'unrecovered') || str_contains($q, 'rebook') || str_contains($q, 'freebie')) {
            $toolsUsed[] = 'read_retention_and_cancellations';
            $context['retention_and_cancellations'] = $this->safePreloadTool('read_retention_and_cancellations', fn () => app(EaLiveCrmReadService::class)->readRetentionAndCancellations(14, 7));
        }

        if (str_contains($q, 'staff') || str_contains($q, 'upsell') || str_contains($q, 'stylist') || str_contains($q, 'leaderboard') || str_contains($q, 'evaluation') || str_contains($q, 'complaint')) {
            $toolsUsed[] = 'read_staff_upsells_and_evaluations';
            $toolsUsed[] = 'read_branch_complaints_and_evals';
            $context['staff'] = $telemetry['staff'] ?? $this->safePreloadTool('read_staff_upsells_and_evaluations', fn () => $this->read_staff_upsells_and_evaluations('all'));
            $context['branch_complaints_and_evals'] = $this->safePreloadTool('read_branch_complaints_and_evals', fn () => app(EaLiveCrmReadService::class)->readBranchComplaintsAndEvals('all'));
        }

        // Org-wide KPI accountability maps & branch-manager 4-pillar comparisons (#11 / #15)
        if (preg_match('/\b(ownership\s+map|kpis?|kpi\s+pillars?|4\s+kpi|failing\s+their|reports?\s+to\s+whom|who\s+is\s+failing|accountability|ahana|rhea|branch\s+manager)\b/i', $q)) {
            $toolsUsed[] = 'read_team_roster_and_kpis';
            $toolsUsed[] = 'read_staff_upsells_and_evaluations';
            $toolsUsed[] = 'read_branch_complaints_and_evals';
            $toolsUsed[] = 'read_branch_stock';
            $toolsUsed[] = 'read_finance_and_eod';
            $context['team_roster_and_kpis'] = $this->safePreloadTool('read_team_roster_and_kpis', fn () => $this->read_team_roster_and_kpis());
            $context['staff'] = $telemetry['staff'] ?? $this->safePreloadTool('read_staff_upsells_and_evaluations', fn () => $this->read_staff_upsells_and_evaluations('all'));
            $context['branch_complaints_and_evals'] = $this->safePreloadTool('read_branch_complaints_and_evals', fn () => app(EaLiveCrmReadService::class)->readBranchComplaintsAndEvals('all'));
            $context['branch_stock'] = $this->safePreloadTool('read_branch_stock', fn () => app(EaLiveCrmReadService::class)->readBranchStock('all'));
            $context['finance_and_eod'] = $this->safePreloadTool('read_finance_and_eod', fn () => app(EaLiveCrmReadService::class)->readFinanceAndEod('all', 'yesterday'));
            if (preg_match('/\b(social|minal|ownership\s+map|across\s+sales)\b/i', $q)) {
                $toolsUsed[] = 'read_social_leads';
                $context['social_leads'] = $this->safePreloadTool('read_social_leads', fn () => app(EaLiveCrmReadService::class)->readSocialLeads('month'));
            }
        }

        if (preg_match('/\b(social\s+leads?|inbound\s+quer(?:y|ies)|organic\s+(?:leads?|instagram|tiktok|facebook|social)|minal)\b/i', $q)) {
            $toolsUsed[] = 'read_social_leads';
            $socialPeriod = str_contains($q, 'today') ? 'today' : (str_contains($q, 'week') ? 'week' : 'month');
            $context['social_leads'] = $this->safePreloadTool('read_social_leads', fn () => app(EaLiveCrmReadService::class)->readSocialLeads($socialPeriod));
        }

        if (preg_match('/\b(ads?|ad_leads?|ad\s+leads?|marketing|reels?|stories|roas|cpl|ctr|cpc|cpm|spend|campaign|kanban)\b/i', $q)) {
            $toolsUsed[] = 'read_marketing_and_ads_pulse';
            $toolsUsed[] = 'read_ad_leads';
            $toolsUsed[] = 'read_ad_campaign_metrics';
            $adRange = str_contains($q, 'yesterday') ? 'yesterday' : (str_contains($q, '14') ? '14d' : (str_contains($q, '7') || str_contains($q, 'week') ? '7d' : 'today'));
            $context['marketing'] = $telemetry['marketing'] ?? $this->safePreloadTool('read_marketing_and_ads_pulse', fn () => $this->read_marketing_and_ads_pulse());
            $context['ad_leads'] = $this->safePreloadTool('read_ad_leads', fn () => app(EaLiveCrmReadService::class)->readAdLeadsByRange($adRange, 'all'));
            $context['ad_campaign_metrics'] = $this->safePreloadTool('read_ad_campaign_metrics', fn () => app(EaLiveCrmReadService::class)->readAdCampaignMetrics('all', 'all', 'all'));
        }

        if (preg_match('/\b(eod|blind\s+eod|shortage|overage|variance|close|expense|profit|cash|card|finance)\b/i', $q)) {
            $eodDate = str_contains($q, 'yesterday') ? 'yesterday' : 'today';
            $toolsUsed[] = 'read_finance_and_eod';
            $context['finance_and_eod'] = $this->safePreloadTool('read_finance_and_eod', fn () => app(EaLiveCrmReadService::class)->readFinanceAndEod('all', $eodDate));
        }

        if (preg_match('/\b(attendance|late|absent|clock|check\s*in|punctual|upsell|notice|warning)\b/i', $q)) {
            $attDate = str_contains($q, 'yesterday') ? 'yesterday' : 'today';
            $toolsUsed[] = 'read_daily_attendance_and_upsells';
            $context['attendance_and_upsells'] = $this->safePreloadTool('read_daily_attendance_and_upsells', fn () => app(EaLiveCrmReadService::class)->readDailyAttendanceAndUpsells($attDate, 'all'));
        }

        if (preg_match('/\b(offers?|promos?|playbook|t&c|terms|services?|menu|combos?|freebies?|price\s+of|how\s+much|ad\s+budget|new\s+year)\b/i', $q)) {
            $toolsUsed[] = 'read_offers_and_services';
            $context['offers_and_services'] = $this->safePreloadTool('read_offers_and_services', fn () => app(EaLiveCrmReadService::class)->readOffersAndServices(null, 'all'));
        }

        if (preg_match('/\b(rituals?|ecommerce|e-commerce|shopify|abandoned|pakistan|pkr)\b/i', $q)) {
            $toolsUsed[] = 'read_rituals_ecommerce';
            $context['rituals_ecommerce'] = $this->safePreloadTool('read_rituals_ecommerce', fn () => app(EaLiveCrmReadService::class)->readRitualsEcommerce('all'));
        }

        if (preg_match('/\b(content(?:\s+calendar)?|upcoming\s+reels?|reels?|stories|cover|covers)\b/i', $q)) {
            $toolsUsed[] = 'read_content_schedule';
            $context['content_schedule'] = $this->safePreloadTool('read_content_schedule', fn () => app(EaLiveCrmReadService::class)->readContentSchedule(7, 'all'));
        }

        if (str_contains($q, 'gap') || str_contains($q, 'chair') || str_contains($q, 'idle') || str_contains($q, 'capacity') || str_contains($q, 'schedule') || str_contains($q, 'empty') || str_contains($q, 'slot') || str_contains($q, 'calendar') || str_contains($q, 'tomorrow') || str_contains($q, 'booking')) {
            $calDate = str_contains($q, 'tomorrow') ? 'tomorrow' : (str_contains($q, 'yesterday') ? 'yesterday' : 'today');
            $toolsUsed[] = 'read_calendar_gaps_and_idle_capacity';
            $toolsUsed[] = 'read_bookings_and_calendar';
            $context['calendar_gaps'] = $telemetry['calendar_gaps'] ?? $this->safePreloadTool('read_calendar_gaps_and_idle_capacity', fn () => $this->read_calendar_gaps_and_idle_capacity('all'));
            $context['bookings_calendar'] = $this->safePreloadTool('read_bookings_and_calendar', fn () => app(EaLiveCrmReadService::class)->readBookingsAndCalendar($calDate, 'all'));
        }

        if (preg_match('/\b(shifts?|on\s+duty|off\s+duty|off-duty|on\s+leave|who\s+is\s+working|roster|scheduled\s+shifts?)\b/i', $q)) {
            $shiftDate = str_contains($q, 'tomorrow') ? 'tomorrow' : (str_contains($q, 'yesterday') ? 'yesterday' : 'today');
            $toolsUsed[] = 'read_shift_schedules';
            $context['shift_schedules'] = $this->safePreloadTool('read_shift_schedules', fn () => app(EaLiveCrmReadService::class)->readShiftSchedules($shiftDate, 'all'));
        }

        if (preg_match('/\b(stock|low\s+stock|out\s+of\s+stock|backbar|par\s+level|reorder|inventory)\b/i', $q)) {
            $toolsUsed[] = 'read_branch_stock';
            $context['branch_stock'] = $this->safePreloadTool('read_branch_stock', fn () => app(EaLiveCrmReadService::class)->readBranchStock('all'));
        }

        if (preg_match('/\b(legal|shaukat|compliance|license|licences|permit|trademark|qid|passport|visa|health\s*card|expir(?:ing|ed)|commercial\s+registration|\bcr\b|contract\s+renewal)\b/i', $q)) {
            $toolsUsed[] = 'read_legal_tasks';
            $toolsUsed[] = 'read_expiring_documents';
            $context['legal_tasks'] = $this->safePreloadTool('read_legal_tasks', fn () => app(EaLiveCrmReadService::class)->readLegalTasks('open'));
            $context['expiring_documents'] = $this->safePreloadTool('read_expiring_documents', fn () => app(EaLiveCrmReadService::class)->readExpiringDocuments(60, 'all'));
        }

        if (preg_match('/\b(last\s+month|previous\s+month|historical|month[\s-]over[\s-]month|mom|qa\s+fail|chat\s+qa|spot\s+check|why.*(?:score|qa|dropped|failed)|20\d{2}-\d{2})\b/i', $q)) {
            $toolsUsed[] = 'read_historical_kpis_and_qa';
            $histMonth = null;
            $isCurrentVsLastComparison = (bool) preg_match('/\b(this\s+month|current\s+month|mtd|compare|versus|vs\.?|month[\s-]over[\s-]month|mom)\b/i', $q);
            if (preg_match('/\b(20\d{2}-\d{2})\b/', $q, $mm)) {
                $histMonth = $mm[1];
            } elseif (! $isCurrentVsLastComparison && preg_match('/\b(last\s+month|previous\s+month)\b/i', $q)) {
                $histMonth = 'last_month';
            }
            $context['historical_kpis_and_qa'] = $this->safePreloadTool('read_historical_kpis_and_qa', fn () => app(EaLiveCrmReadService::class)->readHistoricalKpisAndQa(null, $histMonth, true));
        }

        if (preg_match('/\b(lost\s+leads?|losing\s+leads?|lost\s+reason|disqualif|shrinkage|negative\s+usage|pending\s+approval)\b/i', $q)) {
            if (preg_match('/\b(lost|losing|disqualif)\b/i', $q)) {
                $toolsUsed[] = 'read_lead_queue_details';
                $context['lead_queue_details'] = $this->safePreloadTool('read_lead_queue_details', fn () => app(EaLiveCrmReadService::class)->readLeadQueueDetails('lost'));
            }
            if (preg_match('/\b(shrinkage|negative\s+usage|pending\s+approval)\b/i', $q)) {
                $toolsUsed[] = 'read_branch_stock';
                $context['branch_stock'] = $this->safePreloadTool('read_branch_stock', fn () => app(EaLiveCrmReadService::class)->readBranchStock('all'));
            }
        }

        if (str_contains($q, 'whatsapp') || str_contains($q, 'closer') || str_contains($q, 'pitch') || str_contains($q, 'draft') || preg_match('/write.*(?:whatsapp|pitch|message)/i', $prompt)) {
            $toolsUsed[] = 'draft_whatsapp_closer_pitch';
            $target = $this->extractWhatsappTargetFromPrompt($prompt);
            $context['whatsapp_pitch'] = $this->safePreloadTool('draft_whatsapp_closer_pitch', fn () => $this->draft_whatsapp_closer_pitch($target));
        }

        if (
            str_contains($q, 'expense') || str_contains($q, 'profit') || str_contains($q, 'cost') ||
            str_contains($q, 'finance') || str_contains($q, 'service') || str_contains($q, 'menu') ||
            str_contains($q, 'combo') || str_contains($q, 'product') || str_contains($q, 'stock') ||
            str_contains($q, 'inventory') || str_contains($q, 'retail') || str_contains($q, 'ecommerce') ||
            str_contains($q, 'e-commerce') || str_contains($q, 'shopify') || str_contains($q, 'online') ||
            str_contains($q, 'pakistan') || str_contains($q, 'legal')
        ) {
            $toolsUsed[] = 'read_full_crm_catalog_inventory_finance_and_ecommerce';
            $context['crm_operations'] = $telemetry['crm_operations'] ?? $this->safePreloadTool('read_full_crm_catalog_inventory_finance_and_ecommerce', fn () => $this->read_full_crm_catalog_inventory_finance_and_ecommerce('all'));
        }

        if (preg_match('/(?:lookup|search|find\s+client|find\s+customer)\s+([a-z0-9\+\s]{2,30})/i', $prompt, $m)) {
            $searchTerm = trim($m[1]);
            if ($searchTerm !== '') {
                $toolsUsed[] = 'lookup_client_or_staff';
                $context['lookup'] = $this->safePreloadTool('lookup_client_or_staff', fn () => $this->lookup_client_or_staff($searchTerm));
            }
        }

        if (empty($toolsUsed)) {
            $toolsUsed[] = 'read_revenue_and_bookings';
            $toolsUsed[] = 'read_leads_and_money_brief';
        }

        return $context;
    }

    /**
     * Deterministic markdown-formatted operational summary when AI credentials are missing or unreachable.
     *
     * @param  array<int, array<string, mixed>>  $imageAttachments
     */
    private function buildStructuredFallbackReply(
        string $prompt,
        array $telemetry,
        array $preloadedToolContext,
        array &$toolsUsed,
        array $imageAttachments = []
    ): string {
        $rev = $telemetry['revenue'] ?? [];
        $leads = $telemetry['leads'] ?? [];
        $ops = $telemetry['ops_actions'] ?? [];
        $ret = $telemetry['retention'] ?? [];
        $staff = $telemetry['staff'] ?? [];
        $mkt = $telemetry['marketing'] ?? [];

        $oaToday = number_format((float) ($rev['branches']['old_airport']['today_net_qar'] ?? 0), 0);
        $wkToday = number_format((float) ($rev['branches']['wakrah']['today_net_qar'] ?? 0), 0);
        $todayTotal = number_format((float) ($rev['today_total_net_qar'] ?? 0), 0);
        $mtdNet = number_format((float) ($rev['mtd_total_net_qar'] ?? 0), 0);
        $topQar = number_format((float) ($leads['top_three_potential_qar'] ?? 0), 0);

        $q = strtolower($prompt);
        $blocks = [];

        if (! empty($imageAttachments)) {
            $imgCount = count($imageAttachments);
            $blocks[] = '**Image Attachment Saved (' . $imgCount . ($imgCount === 1 ? ' image' : ' images') . ')**'
                . "\n- Your screenshot/image attachment has been saved to this thread, but live AI vision is currently unavailable (API key unconfigured or temporarily unreachable). Retry once live AI is reachable to inspect the visual contents.";
        }

        if (str_contains($q, 'ops') || str_contains($q, 'pending action') || str_contains($q, 'pending ops') || str_contains($q, 'tracker') || str_contains($q, 'action item')) {
            $openOps = (int) ($ops['open_count'] ?? 0);
            $overdueOps = (int) ($ops['overdue_count'] ?? 0);
            $urgentOps = (int) ($ops['urgent_count'] ?? 0);
            $lines = [
                "**Pending Ops Actions ({$openOps} open · {$overdueOps} overdue · {$urgentOps} urgent)**",
            ];
            $items = $ops['top_pending_items'] ?? [];
            if (!empty($items)) {
                foreach (array_slice($items, 0, 4) as $item) {
                    $statusTag = !empty($item['is_overdue'])
                        ? 'Overdue'
                        : (($item['hours_remaining'] ?? 0) . 'h left');
                    $lines[] = "- **{$item['title']}** — Pending with {$item['assigned_to']} ({$statusTag})";
                }
            } else {
                $lines[] = '- All Ops Tracker action items are currently cleared.';
            }
            $blocks[] = implode("\n", $lines);
        }

        if (str_contains($q, 'lead') || str_contains($q, 'follow-up') || str_contains($q, 'followup') || str_contains($q, 'pipeline')) {
            $openCount = (int) ($leads['open_leads_count'] ?? 0);
            $overdueCount = (int) ($leads['overdue_count'] ?? 0);
            $dueTodayCount = (int) ($leads['due_today_count'] ?? 0);
            $mtdConv = (float) ($leads['mtd_conversion_pct'] ?? 0);
            $topLead = $leads['top_money_leads'][0] ?? ($leads['top_five_leads'][0] ?? null);

            $lines = [
                "**Today's Leads & Follow-Up Pulse**",
                "- **Open Pipeline:** {$openCount} open leads ({$overdueCount} overdue · {$dueTodayCount} due today)",
                "- **MTD Conversion:** {$mtdConv}% (Target: 30%) · **Top 3 Value:** {$topQar} QAR",
            ];
            if ($topLead) {
                $leadName = $topLead['name'] ?? $topLead['customer_name'] ?? 'Top Lead';
                $leadService = $topLead['services'] ?? 'Salon Service';
                $leadVal = number_format((float) ($topLead['estimated_qar'] ?? 0), 0);
                $lines[] = "- **Priority Call:** **{$leadName}** (~{$leadVal} QAR · {$leadService})";
            }
            $blocks[] = implode("\n", $lines);
        }

        if (str_contains($q, 'booking') || str_contains($q, 'branch') || str_contains($q, 'revenue') || str_contains($q, 'airport') || str_contains($q, 'wakrah')) {
            $oaUpcoming = (int) ($rev['branches']['old_airport']['today_upcoming_bookings'] ?? 0);
            $wkUpcoming = (int) ($rev['branches']['wakrah']['today_upcoming_bookings'] ?? 0);
            $oaCompleted = (int) ($rev['branches']['old_airport']['today_completed_visits'] ?? 0);
            $wkCompleted = (int) ($rev['branches']['wakrah']['today_completed_visits'] ?? 0);

            $blocks[] = implode("\n", [
                '**Branch Bookings & Revenue Overview**',
                "- **Today Net Collected:** **{$todayTotal} QAR** (MTD: **{$mtdNet} QAR**)",
                "- **Old Airport:** {$oaToday} QAR net · {$oaCompleted} completed · {$oaUpcoming} upcoming today",
                "- **Wakrah:** {$wkToday} QAR net · {$wkCompleted} completed · {$wkUpcoming} upcoming today",
            ]);
        }

        if (preg_match('/\b(ads?|ad_leads?|marketing|reels?|stories|roas|campaign)\b/i', $q)) {
            $adRev = number_format((float) ($mkt['attributed_ad_revenue_qar'] ?? 0), 0);
            $blocks[] = implode("\n", [
                '**Ad & Content Pulse**',
                "- **MTD Ad Leads:** {$mkt['ad_leads_total']} leads at **{$mkt['ad_conversion_pct']}%** conversion (Target: 20%)",
                "- **Attributed Ad Revenue:** **{$adRev} QAR**",
                "- **Weekly Content:** {$mkt['reels_posted']}/{$mkt['reels_target']} Reels · {$mkt['stories_posted']}/{$mkt['stories_target']} Stories",
            ]);
        }

        if (str_contains($q, 'staff') || str_contains($q, 'upsell') || str_contains($q, 'stylist') || str_contains($q, 'evaluation')) {
            $prorated = number_format((float) ($staff['prorated_target_qar'] ?? 0), 0);
            $topName = $staff['top_stylists'][0]['name'] ?? '—';
            $topAmt = number_format((float) ($staff['top_stylists'][0]['upsell'] ?? 0), 0);
            $blocks[] = implode("\n", [
                '**Staff Upsells & Floor Quality**',
                "- **Prorated Target:** {$prorated} QAR (toward 1,700 QAR monthly target)",
                "- **Top Stylist MTD:** **{$topName}** ({$topAmt} QAR) · **Open Complaints:** {$staff['open_complaints_count']}",
            ]);
        }

        if (str_contains($q, 'retention') || str_contains($q, 'refill') || str_contains($q, 'vip') || str_contains($q, 'package')) {
            $blocks[] = implode("\n", [
                '**Client Retention Radar**',
                "- **Due for Refill:** {$ret['due_for_refill_count']} · **Packages Ending:** {$ret['package_renewal_count']} · **Missing VIPs:** {$ret['bleeding_vips_count']}",
            ]);
        }

        if (isset($preloadedToolContext['finance_and_eod']['spoken_summary'])) {
            $blocks[] = "**Finance & Blind EOD Close**\n- " . $preloadedToolContext['finance_and_eod']['spoken_summary'];
        }

        if (isset($preloadedToolContext['ad_campaign_metrics']['spoken_summary'])) {
            $blocks[] = "**Imported Meta Ad Campaign Metrics**\n- " . $preloadedToolContext['ad_campaign_metrics']['spoken_summary'];
        }

        if (isset($preloadedToolContext['attendance_and_upsells']['spoken_summary'])) {
            $blocks[] = "**Daily Attendance, Upsells & Notices**\n- " . $preloadedToolContext['attendance_and_upsells']['spoken_summary'];
        }

        if (isset($preloadedToolContext['offers_and_services']['spoken_summary'])) {
            $blocks[] = "**Active Offers, Services & Freebies**\n- " . $preloadedToolContext['offers_and_services']['spoken_summary'];
        }

        if (isset($preloadedToolContext['rituals_ecommerce']['spoken_summary'])) {
            $blocks[] = "**Laleen Rituals Ecommerce**\n- " . $preloadedToolContext['rituals_ecommerce']['spoken_summary'];
        }

        if (isset($preloadedToolContext['content_schedule']['spoken_summary'])) {
            $blocks[] = "**Upcoming Content Schedule**\n- " . $preloadedToolContext['content_schedule']['spoken_summary'];
        }

        if (isset($preloadedToolContext['social_leads']['spoken_summary'])) {
            $blocks[] = "**Social Leads (Live CRM)**\n- " . $preloadedToolContext['social_leads']['spoken_summary'];
        }

        if (isset($preloadedToolContext['ad_leads']['spoken_summary'])) {
            $blocks[] = "**Ad Leads (Date-Scoped Live CRM)**\n- " . $preloadedToolContext['ad_leads']['spoken_summary'];
        }

        if (isset($preloadedToolContext['branch_stock']['spoken_summary'])) {
            $blocks[] = "**Branch Stock Alerts**\n- " . $preloadedToolContext['branch_stock']['spoken_summary'];
        }

        if (isset($preloadedToolContext['shift_schedules']['spoken_summary'])) {
            $blocks[] = "**Branch Shift Schedules**\n- " . $preloadedToolContext['shift_schedules']['spoken_summary'];
        }

        if (isset($preloadedToolContext['legal_tasks']['spoken_summary'])) {
            $blocks[] = "**Legal & Compliance Tasks (Shaukat)**\n- " . $preloadedToolContext['legal_tasks']['spoken_summary'];
        }

        if (isset($preloadedToolContext['expiring_documents']['spoken_summary'])) {
            $blocks[] = "**Expiring Staff & Legal Documents**\n- " . $preloadedToolContext['expiring_documents']['spoken_summary'];
        }

        if (isset($preloadedToolContext['historical_kpis_and_qa']['spoken_summary'])) {
            $blocks[] = "**Historical KPIs & QA Insights**\n- " . $preloadedToolContext['historical_kpis_and_qa']['spoken_summary'];
        }

        if (isset($preloadedToolContext['lead_queue_details']['spoken_summary'])) {
            $blocks[] = "**Lead Queue & Lost-Lead Insights**\n- " . $preloadedToolContext['lead_queue_details']['spoken_summary'];
        }

        if (isset($preloadedToolContext['whatsapp_pitch']['whatsapp_message'])) {
            $pitch = $preloadedToolContext['whatsapp_pitch'];
            $blocks[] = "**WhatsApp Draft for {$pitch['client_name']}**\n> {$pitch['whatsapp_message']}";
        }

        if (!empty($blocks)) {
            return implode("\n\n", $blocks);
        }

        return implode("\n", [
            '**Live Salon Snapshot**',
            "- **Revenue Today:** **{$todayTotal} QAR** (Old Airport: {$oaToday} QAR · Wakrah: {$wkToday} QAR · MTD: {$mtdNet} QAR)",
            "- **Leads Desk:** " . (int) ($leads['overdue_count'] ?? 0) . ' overdue follow-ups · ' . (int) ($leads['due_today_count'] ?? 0) . " due today ({$topQar} QAR in top 3 leads)",
            "- **Ops Tracker:** " . (int) ($ops['open_count'] ?? 0) . ' open items (' . (int) ($ops['overdue_count'] ?? 0) . ' overdue)',
        ]);
    }
}
