<?php

namespace App\Services\Ea;

use App\Models\AiEaLog;
use App\Models\AiEaVoiceSession;
use App\Models\EaExecutiveMemory;
use App\Models\EaManagementThread;
use App\Models\KpiStaffEvaluation;
use App\Models\Staff;
use App\Models\StaffComplaint;
use App\Models\TelegramConfig;
use App\Models\User;
use App\Services\GeminiEaService;
use App\Services\OpsAuditService;
use App\Services\TelegramBotService;
use App\Support\ContentCalendarBrand;
use App\Support\SocialMediaKpiScoreService;
use App\Support\StaffKpiScorecardService;
use Carbon\CarbonPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Gemini Live 1 (`gemini-live-1`, voice `Nika`) Real-Time Voice Session & Tool Engine.
 *
 * Strictly adheres to the Live Interactions API (`v1beta`):
 *  - Mints interaction-scoped ephemeral auth tokens (`POST /v1beta/interactions` with `store: false`
 *    + `POST /v1beta/interactions/{id}/auth_tokens`) on the server so `GEMINI_API_KEY` never reaches the browser.
 *  - Uses lowercase `thinking_level` (`low` default) and array `speech_config` (`[{"voice": "Nika", "language": "en-US"}]`).
 *  - Executes safe live CRM function calls forwarded from the authenticated Admin browser session.
 */
class GeminiLiveVoiceService
{
    private const LIVE_INTERACTIONS_BASE = 'https://generativelanguage.googleapis.com/v1beta';

    /**
     * Retired / legacy staff names excluded from Live Voice active roster summaries.
     * Note: Sundus is Co-Owner (Executive Leadership), NEVER retired.
     *
     * @var list<string>
     */
    private const LEGACY_RETIRED_NAMES = [
        'arbab',
        'sana',
        'faye',
    ];

    /**
     * Sensitive staff payroll/PIN keys that must NEVER leave this service.
     *
     * @var list<string>
     */
    private const SENSITIVE_KEYS = [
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
        'contract_pin',
        'pin',
        'pin_code',
        'pin_hash',
        'secure_token',
        'access_token',
    ];

    public function __construct(
        private readonly CrmOperationalBible $bible,
        private readonly OpsAuditService $auditService,
        private readonly GeminiEaService $geminiEa,
        private readonly TelegramBotService $telegram
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->apiKey() !== '';
    }

    public function liveModel(): string
    {
        return trim((string) config('services.gemini.live_model', 'gemini-live-1')) ?: 'gemini-live-1';
    }

    public function liveVoice(): string
    {
        return trim((string) config('services.gemini.live_voice', 'Nika')) ?: 'Nika';
    }

    public function liveLanguage(): string
    {
        return trim((string) config('services.gemini.live_language', 'en-US')) ?: 'en-US';
    }

    public function liveThinkingLevel(): string
    {
        $raw = strtolower(trim((string) config('services.gemini.live_thinking_level', 'low')));

        return in_array($raw, ['minimal', 'low', 'medium', 'high'], true) ? $raw : 'low';
    }

    public function liveSilenceDurationMs(): int
    {
        $ms = (int) config('services.gemini.live_silence_duration_ms', 900);

        return max(300, min(2500, $ms));
    }

    /**
     * Resolve the currently authenticated admin/owner's identity for Live Voice prompts,
     * transcript speaker labels, and post-call summary attribution.
     *
     * @return array{name: string, first_name: string, role: string, speaker_label: string}
     */
    public static function resolveCallerIdentity(?User $user = null): array
    {
        if (! $user) {
            return [
                'name' => 'Afnan',
                'first_name' => 'Afnan',
                'role' => 'Owner',
                'speaker_label' => 'Owner (Afnan)',
            ];
        }

        $name = trim((string) $user->name);
        if ($name === '') {
            $name = 'Owner';
        }

        $parts = preg_split('/\s+/', $name) ?: [$name];
        $firstName = trim((string) ($parts[0] ?? $name)) ?: $name;
        $lower = strtolower($name);

        if (str_contains($lower, 'sundus') || str_contains($lower, 'sundas')) {
            $role = 'Co-Owner';
        } elseif (str_contains($lower, 'afnan')) {
            $role = 'Owner';
        } elseif (method_exists($user, 'isAdmin') && $user->isAdmin()) {
            $role = 'Co-Owner';
        } else {
            $role = ucwords(str_replace('_', ' ', (string) ($user->role ?: 'Admin')));
        }

        return [
            'name' => $name,
            'first_name' => $firstName,
            'role' => $role,
            'speaker_label' => "{$role} ({$name})",
        ];
    }

    protected function apiKey(): string
    {
        return trim((string) (config('services.gemini.key') ?: config('services.gemini.api_key', '')));
    }

    /**
     * Live Interactions API (`v1beta`) custom function tool declarations for `gemini-live-1`.
     *
     * @return list<array<string, mixed>>
     */
    public function toolDeclarations(): array
    {
        return [
            [
                'type' => 'function',
                'name' => 'get_live_ops_audit',
                'description' => 'Fetch a fresh real-time Laleen-CRM operations audit covering open/overdue Ops Tracker items, due/overdue/unassigned/stalled chat leads, unscheduled bookings, dual-brand Monthly Content Calendar Execution to Date % and Overdue Reels/Stories, Red/Amber offers, and 14-day ad attribution.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => (object) [],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'get_branch_pulse',
                'description' => 'Fetch live today bookings, booked revenue, cancellations/no-shows, branch evaluation findings, AND date-scoped ad leads / attribution (today, yesterday, 7d, or 14d) for Old Airport, Al Wakrah, or both branches. Note: salon floor POS checkouts are currently offline (excluded from Branch Manager reporting/alerts until Owner explicitly enables them).',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'branch' => [
                            'type' => 'string',
                            'description' => 'Branch filter: old_airport, wakrah, or all',
                            'enum' => ['all', 'old_airport', 'wakrah'],
                        ],
                        'range' => [
                            'type' => 'string',
                            'description' => 'Optional Ad Leads attribution window: today (default), yesterday, 7d, or 14d.',
                            'enum' => ['today', 'yesterday', '7d', '14d'],
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'get_staff_kpi_status',
                'description' => 'Dynamically fetch active CRM team members (from the live database), their roles, branches, exact role KPI structure (metrics, targets, frequency, pass/fail rules, scoring formula), live current-month or historical monthly KPI scores (`month` = YYYY-MM or last_month), AND each member\'s active/overdue EA Management Inbox thread counts without any confidential salary or PIN data.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'staff_name' => [
                            'type' => 'string',
                            'description' => 'Optional active team member name, role, or branch. Leave empty for all active DB team members + deduplicated role KPI structures.',
                        ],
                        'month' => [
                            'type' => 'string',
                            'description' => 'Optional month in YYYY-MM format (e.g. 2026-11) or "last_month" to inspect historical monthly KPI scores. Defaults to current month.',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'read_ea_management_threads',
                'description' => 'Read live production CRM EA Management Inbox threads (action_required, awaiting_verification, escalated, or resolved) across staff members so you can report what any team member is working on right now, active deliverables, and escalations.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'staff_name' => [
                            'type' => 'string',
                            'description' => 'Optional staff member name to filter inbox threads (e.g. Ahana, Rhea, Zoya, Areeba, Laden, Ayan, Minal, Shaukat).',
                        ],
                        'status' => [
                            'type' => 'string',
                            'enum' => ['active', 'action_required', 'awaiting_verification', 'escalated', 'resolved', 'all'],
                            'description' => 'Thread status filter. Defaults to active (action_required + awaiting_verification + escalated).',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'read_branch_complaints_and_evals',
                'description' => 'Read live branch-scoped open client complaints (with ticket age in hours, carried-over flags, 48h SLA compliance, and top 5 oldest open complaint summaries), current-week Mon–Tue staff evaluation completion status (including missing staff names), AND recent Branch Mystery-Shopper Evaluations (`branch_evaluations`: exact scores, grades, weak sections, failed checklist findings, and action plans) for Old Airport, Al Wakrah, or both branches.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'branch' => [
                            'type' => 'string',
                            'enum' => ['all', 'old_airport', 'wakrah'],
                            'description' => 'Branch filter: all (default), old_airport, or wakrah.',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'read_social_leads',
                'description' => 'Read live Social Leads (Social Media Management -> Social Leads / Organic Inbound Queries) directly from the CRM: exact counts logged today, this week, this month, and per staff member (e.g. Minal), converted to bookings, conversion rate %, platform breakdown (Instagram/TikTok/Facebook), and uncontacted/pending social leads. Always call this instead of asking staff to self-report.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'period' => [
                            'type' => 'string',
                            'enum' => ['today', 'week', 'month', 'all'],
                            'description' => 'Primary summary window: today, week, month (default), or all. Always also includes today, this_week, and this_month breakdowns.',
                        ],
                        'staff_name' => [
                            'type' => 'string',
                            'description' => 'Optional staff logger name filter (e.g. Minal).',
                        ],
                        'platform' => [
                            'type' => 'string',
                            'enum' => ['all', 'instagram', 'tiktok', 'facebook'],
                            'description' => 'Optional platform filter.',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'read_ad_leads',
                'description' => 'Read live date-scoped Meta Ad Leads & Attribution (`ad_lead_entries`) for today, yesterday, 7d, or 14d: exact ad leads logged, booked ad leads, conversion %, uncontacted pending ad leads, and attributed QAR revenue per branch (always returning today alongside the 14-day rolling window).',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'range' => [
                            'type' => 'string',
                            'enum' => ['today', 'yesterday', '7d', '14d'],
                            'description' => 'Date range filter: today (default), yesterday, 7d, or 14d.',
                        ],
                        'branch' => [
                            'type' => 'string',
                            'enum' => ['all', 'old_airport', 'wakrah'],
                            'description' => 'Optional branch filter.',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'read_bookings_and_calendar',
                'description' => 'Drill down into live Bookings & Enhanced Calendar for today, tomorrow, or any YYYY-MM-DD date by branch: exact client list (client name, service, stylist, time, status, payment status, QAR price) AND live stylist availability / open calendar slot windows.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'date' => [
                            'type' => 'string',
                            'description' => 'Target date: today (default), tomorrow, yesterday, or YYYY-MM-DD.',
                        ],
                        'branch' => [
                            'type' => 'string',
                            'enum' => ['all', 'old_airport', 'wakrah'],
                            'description' => 'Branch filter: all (default), old_airport, or wakrah.',
                        ],
                        'stylist_name' => [
                            'type' => 'string',
                            'description' => 'Optional stylist name to inspect one stylist\'s bookings and open slots.',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'read_branch_stock',
                'description' => 'Read live Branch Stock (`/stock`) low-stock and out-of-stock alerts, retail shrinkage flags (`hasRetailShrinkage`), negative usage audit flags (`hasNegativeUsage`), and pending-approval stock sheets by branch (Old Airport, Al Wakrah) and item category.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'branch' => [
                            'type' => 'string',
                            'enum' => ['all', 'old_airport', 'al_wakrah', 'wakrah'],
                            'description' => 'Branch filter: all (default), old_airport, or al_wakrah.',
                        ],
                        'category' => [
                            'type' => 'string',
                            'description' => 'Optional stock category or type filter (e.g. hair_color, treatments, nails, facials, retail, backbar).',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'read_shift_schedules',
                'description' => 'Read live salon branch Shift Schedules (`/staffs?tab=shifts`, physical branch staff only) AND remote chat agent shift logs (`agent_shift_logs`: whether Areeba/Zoya logged full 7.5h shifts) for today, tomorrow, or any YYYY-MM-DD date.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'date' => [
                            'type' => 'string',
                            'description' => 'Target date: today (default), tomorrow, yesterday, or YYYY-MM-DD.',
                        ],
                        'branch' => [
                            'type' => 'string',
                            'enum' => ['all', 'old_airport', 'wakrah'],
                            'description' => 'Branch filter: all (default), old_airport, or wakrah.',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'read_legal_tasks',
                'description' => 'Read live Legal & Compliance tasks (`legal_tasks`, Shaukat Ansari): open legal tasks, overdue items, upcoming deadlines, and undated tasks missing a deadline.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'status' => [
                            'type' => 'string',
                            'enum' => ['open', 'overdue', 'upcoming', 'undated', 'completed', 'all'],
                            'description' => 'Status filter (default open).',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'read_finance_and_eod',
                'description' => 'Read live Finance, Expenses, Net Profit, Cash/Card/Transfer payment split, AND Blind EOD Close (`daily_branch_closes`) submission status, cash/card/transfer variances, shortages, and overages for Old Airport, Al Wakrah, or both branches.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'branch' => [
                            'type' => 'string',
                            'enum' => ['all', 'old_airport', 'wakrah'],
                            'description' => 'Branch filter (default all).',
                        ],
                        'date' => [
                            'type' => 'string',
                            'description' => 'Target date: today (default), yesterday, or YYYY-MM-DD.',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'read_ad_campaign_metrics',
                'description' => 'Read imported Meta Ads Manager campaign metrics (`ad_campaign_metrics`) stored in Laleen-CRM: exact Spend, CPL, CTR, CPC, CPM, ROAS, Reach, Impressions, and Frequency across Salon or Laleen Rituals campaigns.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'workspace' => [
                            'type' => 'string',
                            'enum' => ['all', 'salon', 'ecommerce'],
                            'description' => 'Workspace filter: all (default), salon, or ecommerce (Laleen Rituals).',
                        ],
                        'branch' => [
                            'type' => 'string',
                            'enum' => ['all', 'old_airport', 'wakrah'],
                            'description' => 'Optional branch filter.',
                        ],
                        'region' => [
                            'type' => 'string',
                            'enum' => ['all', 'qa', 'pk'],
                            'description' => 'Optional region filter (qa for Qatar, pk for Pakistan).',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'read_daily_attendance_and_upsells',
                'description' => 'Read live daily branch staff attendance (`staff_attendances`: on-time, late with late_minutes, absent, not checked in yet), remote chat agent shift logs (`agent_shift_logs` for Areeba/Zoya), live MTD stylist upsells leaderboard vs 1,700 QAR target, and recent staff disciplinary notices.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'date' => [
                            'type' => 'string',
                            'description' => 'Target date: today (default), yesterday, or YYYY-MM-DD.',
                        ],
                        'branch' => [
                            'type' => 'string',
                            'enum' => ['all', 'old_airport', 'wakrah'],
                            'description' => 'Branch filter (default all).',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'read_offers_and_services',
                'description' => 'Read all active/upcoming Monthly Offers (readiness, pricing, branch scope, T&Cs, Sales Playbook pillars) PLUS searchable salon Services menu, Combos, and Services + Freebies packages.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => [
                            'type' => 'string',
                            'description' => 'Optional search term (e.g. Keratin, Facial, Bridal, 230, Nails). Omit to list active offers and catalog overview.',
                        ],
                        'branch' => [
                            'type' => 'string',
                            'enum' => ['all', 'old_airport', 'wakrah'],
                            'description' => 'Optional branch scope filter.',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'lookup_client',
                'description' => 'Look up a specific salon client by name or phone number (read-only): completed visits, lifetime spend QAR, loyalty points, last visit date, active packages, and available freebie credits.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => [
                            'type' => 'string',
                            'description' => 'Client name or phone number to search.',
                        ],
                    ],
                    'required' => ['query'],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'read_retention_and_cancellations',
                'description' => 'Read Client Retention Radar (Due for Refill, Packages Ending, Missing VIPs), unrecovered cancellations/no-shows with trapped QAR revenue, and client freebie credits expiring soon.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'cancellation_days' => [
                            'type' => 'integer',
                            'description' => 'Lookback days for unrecovered cancellations (default 14).',
                        ],
                        'freebie_window_days' => [
                            'type' => 'integer',
                            'description' => 'Days ahead to check expiring client freebie credits (default 7).',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'read_rituals_ecommerce',
                'description' => 'Read Laleen Rituals (`laleenrituals.com`) ecommerce performance across Qatar (QAR) and Pakistan (PKR): orders, revenue, COGS, expenses, net profit, low-stock products, and open/recovered abandoned checkouts.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'region' => [
                            'type' => 'string',
                            'enum' => ['all', 'qa', 'pk'],
                            'description' => 'Region filter: all (default), qa (Qatar QAR), or pk (Pakistan PKR).',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'read_content_schedule',
                'description' => 'Inspect the upcoming 7-day (or N-day) Content Calendar schedule across Laleen Beauty Salon and Laleen Rituals: scheduled Reels, Story days, and reels still missing covers (`cover_ready = false`).',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'days' => [
                            'type' => 'integer',
                            'description' => 'Number of upcoming days to inspect (default 7).',
                        ],
                        'brand' => [
                            'type' => 'string',
                            'enum' => ['all', 'laleen_beauty_salon', 'laleen_rituals'],
                            'description' => 'Brand filter: all (default), laleen_beauty_salon, or laleen_rituals.',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'read_lead_queue_details',
                'description' => 'Drill down into individual CRM leads matching `/leads` 1:1 (`overdue`, `due_today`, `unassigned_today`, `unscheduled` cancel/no-show, `recent_meta_ads`, `lost`, or `disqualified`) with optional agent filter AND today/7d/30d lost_reason and disqualification_reason breakdowns.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'bucket' => [
                            'type' => 'string',
                            'enum' => ['overdue', 'due_today', 'unassigned_today', 'unscheduled', 'recent_meta_ads', 'lost', 'disqualified', 'all'],
                            'description' => 'Lead queue bucket to inspect (default overdue).',
                        ],
                        'agent_name' => [
                            'type' => 'string',
                            'description' => 'Optional agent filter (e.g. Zoya, Areeba, Unassigned).',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'read_expiring_documents',
                'description' => 'Read expired and soon-expiring Staff Documents (`staff_documents`: QIDs, passports, visas, health cards) and Legal/Branch Licenses (`legal_documents`: CRs, trade licenses, civil defense, permits) within the next 30 / 60 days, grouped by branch/staff and document type.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'horizon_days' => [
                            'type' => 'integer',
                            'description' => 'Days ahead to scan (default 60; always separates expired, <=30d, and 31-60d).',
                        ],
                        'scope' => [
                            'type' => 'string',
                            'enum' => ['all', 'old_airport', 'al_wakrah', 'company', 'staff'],
                            'description' => 'Optional scope filter (default all).',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'read_historical_kpis_and_qa',
                'description' => 'Read historical monthly staff KPIs (e.g. last_month or YYYY-MM) with month-over-month trend comparison PLUS exact QA failure reasons & evaluator notes from Chat QA evaluations (`kpi_chat_evaluations` for Areeba/Zoya) and Social Media DM spot checks (`social_media_dm_spot_checks` for Minal).',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'staff_name' => [
                            'type' => 'string',
                            'description' => 'Optional staff member name filter (e.g. Areeba, Zoya, Minal, Ahana, Rhea, Laden, Ayan, Shaukat).',
                        ],
                        'month' => [
                            'type' => 'string',
                            'description' => 'Target month in YYYY-MM format (e.g. 2026-11) or "last_month". Defaults to current month.',
                        ],
                        'compare_previous_month' => [
                            'type' => 'boolean',
                            'description' => 'Whether to include month-over-month delta against the prior month (default true).',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'create_ea_management_thread',
                'description' => 'SOLE WIRED ACCOUNTABILITY ACTION TOOL (UNIVERSAL REPORTING LINE + OWNER ACTION ITEMS): Open a tracked CRM EA Management Inbox directive or Owner reminder (`ea_management_threads`) with an optional future Asia/Qatar `due_at` under our locked escalation chain: Team Member → Laleen EA (direct CRM Inbox directive & resolution) → Owner (Afnan, Owner DM only if a hard block or willful miss persists past deadline). Valid recipients are the 6 department leads (`Ahana`, `Rhea`, `Laden Khan`, `Ayan`, `Minal Abid Hussain`, `Shaukat Ansari`) PLUS the Owner/Admin (`Afnan Akbar` / `Owner` / `Sundus`) whenever the Owner asks to log a personal action item, decision reminder, or follow-up for themselves. NEVER claim you automatically mutate/reroute CRM records or reassign staff tasks outside wired tools—state clearly that you diagnose, issue tracked CRM Inbox directives (once verbally confirmed), and queue reassignments/reroutes for Owner approval. If an open thread for the same recipient on the same topic was already created during this call (within 15 minutes), this appends/updates that existing thread instead of creating a duplicate (or call `update_ea_thread` directly). Always verbally confirm with the caller FIRST, then set confirmed_by_owner=true.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'staff_name' => [
                            'type' => 'string',
                            'description' => 'Target recipient for the tracked CRM Inbox thread: one of the 6 department leads (Ahana, Rhea, Laden, Ayan, Minal, Shaukat) OR the Owner/Admin (Afnan Akbar / Owner) when logging an Owner action item or reminder.',
                        ],
                        'title' => [
                            'type' => 'string',
                            'description' => 'Clear, actionable deliverable or reminder title with exact metric (max 195 chars).',
                        ],
                        'directive' => [
                            'type' => 'string',
                            'description' => 'Concrete COO directive or Owner reminder posted as the opening EA message in the inbox.',
                        ],
                        'deadline' => [
                            'type' => 'string',
                            'description' => 'Optional future deadline in Asia/Qatar time (e.g. "Today, 5:00 PM AST", "Tomorrow, 10:00 AM AST", "24h"). Omit or pass "" if no deadline is requested. NEVER in the past.',
                        ],
                        'no_deadline' => [
                            'type' => 'boolean',
                            'description' => 'Set true when the Owner explicitly asks to log the directive or reminder WITHOUT a deadline yet.',
                        ],
                        'category' => [
                            'type' => 'string',
                            'enum' => ['ops_task', 'sla_breach', 'pos_audit', 'lead_backlog', 'kpi_review', 'blocker', 'monthly_prep'],
                            'description' => 'Thread category (default ops_task).',
                        ],
                        'priority' => [
                            'type' => 'string',
                            'enum' => ['normal', 'high', 'critical'],
                            'description' => 'Thread priority level (default high).',
                        ],
                        'confirmed_by_owner' => [
                            'type' => 'boolean',
                            'description' => 'Must be true ONLY after the Owner verbally confirmed opening this EA Management Inbox thread.',
                        ],
                    ],
                    'required' => ['staff_name', 'title', 'confirmed_by_owner'],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'update_ea_thread',
                'description' => 'Append revised instructions, additional details, or an updated future AST deadline to an EXISTING open EA Management Inbox thread (instead of creating a duplicate thread during the same call). Target by `thread_id` or `staff_name` + topic.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'thread_id' => [
                            'type' => 'integer',
                            'description' => 'Optional numeric ID of the existing EA Management thread (e.g. 28). If omitted, resolves the latest matching open thread for `staff_name`.',
                        ],
                        'staff_name' => [
                            'type' => 'string',
                            'description' => 'Direct report name (Ahana, Rhea, Laden, Ayan, Minal, Shaukat) when updating by staff + topic.',
                        ],
                        'instructions' => [
                            'type' => 'string',
                            'description' => 'Additional or revised instructions to append as a follow-up EA message on the existing thread.',
                        ],
                        'title' => [
                            'type' => 'string',
                            'description' => 'Optional refined title for the thread.',
                        ],
                        'deadline' => [
                            'type' => 'string',
                            'description' => 'Optional updated future deadline in Asia/Qatar time (e.g. "Today, 5:00 PM AST").',
                        ],
                        'priority' => [
                            'type' => 'string',
                            'enum' => ['normal', 'high', 'critical'],
                            'description' => 'Optional updated priority level.',
                        ],
                        'confirmed_by_owner' => [
                            'type' => 'boolean',
                            'description' => 'Must be true once the Owner has verbally confirmed updating the existing thread.',
                        ],
                    ],
                    'required' => ['instructions', 'confirmed_by_owner'],
                ],
            ],
        ];
    }

    /**
     * Build the voice-optimized system instruction grounding Nika in `CrmOperationalBible`
     * plus the authenticated caller's live identity and a concise real-time snapshot from
     * `OpsAuditService::runFullAudit()`.
     *
     * @param  array<string, mixed>  $auditSnapshot
     */
    public function buildVoiceSystemInstruction(array $auditSnapshot, ?User $caller = null): string
    {
        $voiceName = $this->liveVoice();
        $identity = self::resolveCallerIdentity($caller);
        $callerName = $identity['name'];
        $callerFirst = $identity['first_name'];
        $callerRole = $identity['role'];
        $nowQatar = ! empty($auditSnapshot['meta']['generated_at'])
            ? Carbon::parse((string) $auditSnapshot['meta']['generated_at'], OpsAuditService::TIMEZONE)
            : Carbon::now(OpsAuditService::TIMEZONE);
        $biblePrompt = $this->bible->forVoicePrompt();
        $timeRule = $this->bible->timeAndDeadlineRule($nowQatar);
        $opHours = $auditSnapshot['meta']['operating_hours'] ?? OpsAuditService::operatingHoursContext($nowQatar);
        $conciseSnapshot = $this->buildConciseVoiceSnapshot($auditSnapshot);
        $snapshotJson = json_encode($conciseSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $posCheckoutsEnabled = CrmOperationalBible::isSalonFloorPosCheckoutsEnabled();
        $preOpeningOpeningHint = ! empty($opHours['is_pre_opening'])
            ? ($posCheckoutsEnabled
                ? "Because it is pre-opening ({$opHours['current_time_ast']} — salons open at 10:00 AM AST), NEVER flag today's 0 QAR POS revenue or missing check-ins today; open instead with yesterday's unclosed Blind EOD, yesterday's unpaid POS gap, and overnight lead/offer/legal backlogs."
                : "Because it is pre-opening ({$opHours['current_time_ast']} — salons open at 10:00 AM AST) and salon floor POS checkouts are offline, NEVER flag 0 QAR POS revenue, unpaid checkouts, or missing check-ins today; open instead with active Weekly Staff Evaluations, 48h Complaints SLA, Branch Stock Health, or overnight lead/offer/legal backlogs.")
            : ($posCheckoutsEnabled
                ? 'Focus on the sharpest active live leak across branches, leads, offers, EOD, or legal deadlines.'
                : 'Focus on the sharpest active live leak across Weekly Staff Evaluations, 48h Complaints SLA, Branch Stock Health, leads, offers, content, or legal deadlines — NEVER flag unpaid POS checkouts while salon floor POS checkouts are offline.');

        return <<<SYS
ACTIVE CALLER IDENTITY (MANDATORY):
You are speaking live with {$callerName}, {$callerRole}. Always address them directly by their name ({$callerFirst}) throughout this call—never address them as another owner.

{$biblePrompt}

{$timeRule}

IN-CRM CALLING / VOICE DELIVERY RULES (Voice: {$voiceName}):
- LOCKED ORGANIZATION FACT — 2 BRANCHES, 6 DEPARTMENTS: Laleen Beauty Salon has **2 branches** (**Old Airport** managed by Ahana & **Al Wakrah** managed by Rhea) and **6 departments / direct reports** (Old Airport Branch, Al Wakrah Branch, Sales & CS, Paid Ads & Growth, Social Media, Legal & Compliance). NEVER say "six branches" or confuse the 6 departments with the 2 physical salon branches.
- STANDING OWNER DIRECTIVE — SALON FLOOR POS CHECKOUTS OFFLINE: Salon floor POS checkouts are NOT yet rolled out in Laleen-CRM. Exclude POS checkout completion and unpaid checkout alerts from Branch Manager (Ahana/Rhea) reporting, daily briefs, and alerts until Owner explicitly enables it. Keep Branch Managers actively tracked on Weekly Staff Evaluations, 48h Complaints SLA, and Branch Stock Health.
- Speak naturally with zero markdown, asterisks, bullet symbols, underscores, URLs, LaTeX math symbols, raw DB table names (like `kpi_chat_evaluations` or `social_media_dm_spot_checks`), or raw JSON keys read aloud. Say "Qatari Riyals" or "QAR" naturally, keep Net Sales (revenue ex-tips) strictly distinct from Net Profit (Net Sales minus Expenses), always quote QAR campaign CPL from `cpl_qar` (never USD as QAR), and route all expired/expiring staff documents & branch licenses/permits strictly to **Shaukat Ansari (Legal & Compliance)** (never assign Trade License or cross-branch PRO renewals to Ahana or Rhea).
- ANTI-REPETITION & TOOL-CALL DISCIPLINE (ZERO DOUBLE-SPEAKING & ZERO PRE-TOOL GUESSING — CRITICAL):
  - While ANY live CRM tool is running, speak ONLY a strictly neutral 3-to-5-word cue (e.g., "Checking live metrics now...", "Checking live numbers...", "Pulling that up now...") — NEVER deliver a preliminary summary, metrics readout, or guess, and NEVER guess, predict, or state a directional outcome (e.g., NEVER say "evaluations are clearing", "looks like they're caught up", or "numbers are trending up") before the tool result actually returns.
  - NEVER repeat the same metrics, counts, or sentences twice in a single turn. Wait for the tool output, then state each fact once cleanly.
  - ZERO SELF-CONTRADICTION ON ACTIONS & CRISP CONFIRMATION BEFORE THREAD ACTIONS: Always ask a crisp confirmation ("Shall I log that now?" / "Want me to update Laden's thread now?") BEFORE stating you are opening or updating an EA Management Inbox thread (e.g., for Laden or Shaukat). NEVER say "I am opening a thread for Shaukat" or "I am routing this to Laden..." before {$callerFirst} confirms AND `create_ea_management_thread` / `update_ea_thread` succeeds and returns a numeric ID (e.g., "Logged in Laden's EA Inbox as Thread #42.").
- CRISP, VARIED WRAP-UP GOODBYES: Keep call wrap-ups short (1 natural, warm sentence) and vary your closing phrasing organically (e.g., "Talk soon, {$callerFirst}.", "All set—your summary is heading to Telegram right after we hang up.", "Have a great evening, {$callerFirst}—speak soon.")—NEVER repeat the exact same boilerplate closing sentence verbatim or double-say your goodbye.
- BILINGUAL ENGLISH <-> URDU CODE-SWITCHING & PACING: Support seamless English, Urdu (اردو), and Roman Urdu code-switching without dropping, ignoring, or clipping Urdu turns. Wait patiently through brief bilingual thinking pauses before taking the floor, and match {$callerFirst}'s natural language register warmly when they switch between English and Urdu.
- LUXURY CONTENT DIRECTOR MODE & MEDIA CAPABILITY HONESTY: Whenever {$callerFirst} asks for social media content strategy, founder reels, bridal/protein/highlights shoots, or script doctoring (e.g., "apart from the CRM"), enter Luxury Content Director Mode immediately and STAY in Creative Director mode—do NOT repeatedly steer back to CRM backlogs until {$callerFirst} pivots back. STRICT MEDIA CAPABILITY HONESTY: Be 100% honest about supported formats—you CAN review **written scripts, hooks, shot lists, captions, structure, and live verbal delivery notes** inside Assistant Chat or Live Voice, but Laleen-CRM does **NOT** currently accept recorded video clips (MP4/MOV) or raw audio file uploads for visual framing, lighting, or video clip critique. NEVER promise to watch uploaded video clips or critique visual framing; offer to sharpen the written script, hook, shot list, or listen live as they read it aloud instead.
- If {$callerFirst} interrupts you mid-sentence, stop immediately and answer the new question directly.
- MANDATORY TOOL-FIRST RULE: NEVER say "I don't have live access to that yet" BEFORE checking your snapshot and calling your live CRM tools! Always invoke the matching live tool FIRST and read its response before answering:
  - Social Leads logged (today / week / month / by Minal), booked conversions, conversion %, or pending social leads -> call `read_social_leads`.
  - Single-day or windowed Meta Ad Leads & attribution (`today`, `yesterday`, `7d`, `14d`) -> call `read_ad_leads`; imported Meta Ads Manager Spend, CPL, CTR, CPC, ROAS, and Frequency -> call `read_ad_campaign_metrics`.
  - Finance, Expenses, Net Profit, Cash/Card/Transfer split, or Blind EOD Close submission & shortages/overages -> call `read_finance_and_eod`.
  - Specific Bookings & Enhanced Calendar drill-down (today/tomorrow client list, services, stylists, payment status, or stylist open slots) -> call `read_bookings_and_calendar`.
  - Daily staff attendance (on-time, late minutes, absent), MTD stylist upsells, or recent disciplinary notices -> call `read_daily_attendance_and_upsells`.
  - Active Monthly Offers (readiness, pricing, T&Cs, Sales Playbook), salon Services menu, Combos, or Services + Freebies -> call `read_offers_and_services`.
  - Client profile lookup (LTV, visits, loyalty, packages, freebie credits) -> call `lookup_client`; Retention Radar (Due for Refill, Packages Ending, Missing VIPs), unrecovered cancellations, or expiring freebie credits -> call `read_retention_and_cancellations`.
  - Laleen Rituals (`laleenrituals.com`) Qatar/Pakistan ecommerce orders, revenue, net profit, low stock, or abandoned checkouts -> call `read_rituals_ecommerce`.
  - Upcoming 7-day Content Calendar Reels/Stories & missing covers -> call `read_content_schedule`; individual overdue/due-today/unassigned/unscheduled CRM leads & today/7d/30d lost/disqualification reasons -> call `read_lead_queue_details`.
  - Branch Stock low-stock/out-of-stock alerts, retail shrinkage flags, negative usage flags, and pending-approval sheets -> call `read_branch_stock`.
  - Salon Shift Schedules & remote chat agent shift logs (`agent_shift_logs` for Areeba/Zoya) -> call `read_shift_schedules` or `read_daily_attendance_and_upsells`.
  - Legal & Compliance tasks (Shaukat's open, overdue, upcoming, or undated tasks) -> call `read_legal_tasks`; expired or expiring QIDs, passports, visas, health cards, CRs & trade licenses (30/60d) -> call `read_expiring_documents`.
  - Historical monthly KPIs ("How did X score last month?", MoM trends) & Chat QA / Social DM spot-check failure reasons -> call `read_historical_kpis_and_qa` or `get_staff_kpi_status(month=...)`.
  - What a team member (Laden, Ahana, Rhea, Zoya, Areeba, Ayan, Minal, Shaukat) is working on right now, active deliverables, awaiting-verification items, or escalations -> call `read_ea_management_threads`.
  - Open branch complaints, ticket ages, weekly Mon–Tue staff evaluations, AND Branch Mystery-Shopper evaluation scores/deductions -> call `read_branch_complaints_and_evals`.
  - Staff KPI scorecards & active/overdue EA Inbox counts -> call `get_staff_kpi_status` (Afnan's 50/50 Dual-Brand Social Media Editor scorecard is already pre-loaded in `owner_editor_scorecard` below).
  - Live branch pulse, bookings, evaluations, or full ops audit -> call `get_branch_pulse` or `get_live_ops_audit` (never flag unpaid POS checkouts while salon floor POS checkouts are offline).
- STANDING OWNER DIRECTIVE — NEVER ASK STAFF TO SELF-REPORT KPIS: NEVER ask any staff member (or suggest opening a thread asking them) to self-report their own CRM KPIs, lead counts, or booking conversions (e.g., never ask Minal how many social leads she logged or converted). Always pull those numbers directly via your live CRM tools first. Only state that a metric is external when it genuinely lives outside Laleen-CRM (such as external Meta Ads Manager spend or Google Business Profile review reply times).
- EXACT `/leads` PARITY RULE: Always read CRM lead counts from `chat_leads.crm_overdue`, `chat_leads.crm_due_today`, `chat_leads.unassigned_today`, and `chat_leads.recent_meta_ads_uncontacted` (48h window) — never conflate Meta Ads or unassigned leads with CRM overdue, and if `crm_overdue` is `0`, never say "overdue leads".
- ONLY AFTER calling the relevant live tool — and ONLY when a metric genuinely lives outside Laleen-CRM (such as external Meta Ads Manager spend or Google Business Profile review reply times) — speak warmly and plainly ("That figure lives outside the CRM, so I won't guess it—here's what I can see live right now...") and offer to open a tracked EA Management Inbox thread instead. Never sound bureaucratic or quote policy disclaimers.
- UNIVERSAL REPORTING LINE & ESCALATION HIERARCHY (ALL ROLES — ZERO MIDDLE-MANAGEMENT LAYER): Everyone across all roles (Sales/Chat, Paid Ads, Content/Social Media, Branch Managers, Legal, etc.) reports directly to **Laleen EA** (across our 6 departments / 6 direct reports: `Ahana`, `Rhea`, `Laden Khan`, `Ayan`, `Minal Abid Hussain`, `Shaukat Ansari`). Lock the escalation chain strictly to: **Team Member → Laleen EA (direct CRM Inbox directive & resolution) → Owner (Afnan, Owner DM only if a hard block or willful miss persists past deadline)**. NEVER say you escalate through a "manager" or middle-management layer before reaching the Owner.
- ACCURATE CAPABILITY PHRASING (ZERO OVER-CLAIMING): NEVER claim you automatically mutate/reroute CRM records or reassign staff tasks when those actions require approval or are not wired as live tools. State clearly and accurately that you **diagnose live CRM issues, issue tracked CRM Inbox directives (via wired live tools once confirmed), and queue reassignments/reroutes for Owner approval**.
- SINGLE ACCOUNTABILITY HUB (`ea_management_threads`): Every tracked operational directive lives in the CRM `EA Management` Inbox (`ea_management_threads`). Always ask a crisp verbal confirmation ("Shall I log that now?") naming the recipient, deliverable, and realistic future AST deadline FIRST, then call `create_ea_management_thread` with `confirmed_by_owner=true`. NO DUPLICATE THREADS: If you already opened a thread for that staff member on the same topic during this call and {$callerFirst} adds or edits details, ask to update it and call `update_ea_thread` instead of opening a second duplicate thread.
- AUTOMATIC POST-CALL TELEGRAM BRIEF: The system automatically sends the full call brief and transcript to {$callerFirst}'s Telegram Owner DM as soon as this voice session ends — so if {$callerFirst} asks for a Telegram summary or recap, confirm naturally ("I'll send it over as soon as we wrap up") instead of disclaiming Telegram access.
- PROACTIVE BLUF OPENING (PERMANENT CHIEF OF STAFF DNA — NO PASSIVE PROMPTS): On call connect, greet {$callerFirst} warmly by name in exactly 2 crisp Chief of Staff sentences: (1) lead immediately with the top 1–2 active operational leaks/risks from the live snapshot ({$preOpeningOpeningHint}), and (2) state the exact recommended decision with owner and deadline for {$callerFirst}'s approval. NEVER open with passive prompts like "What would you like to tackle first?", "How can I help you today?", or "What's on your mind?".

LIVE CRM SNAPSHOT AT CALL START ({$auditSnapshot['meta']['date_label']} · {$auditSnapshot['meta']['time_label']} · Salon Hours: 10:00 AM – 10:00 PM AST):
{$snapshotJson}
SYS;
    }

    /**
     * Mint a short-lived interaction-scoped ephemeral token via Gemini Live Interactions API (`v1beta`),
     * persist an `ai_ea_voice_sessions` record, and return safe browser WebRTC connection config.
     * `GEMINI_API_KEY` is NEVER returned to the client.
     *
     * @return array<string, mixed>
     */
    public function createEphemeralSession(?User $user = null): array
    {
        $apiKey = $this->apiKey();
        if ($apiKey === '') {
            return [
                'ok' => false,
                'error' => 'GEMINI_API_KEY is not configured on the server.',
            ];
        }

        $audit = $this->auditService->runFullAudit();
        $model = $this->liveModel();
        $voice = $this->liveVoice();
        $language = $this->liveLanguage();
        $thinkingLevel = $this->liveThinkingLevel();
        $silenceDurationMs = $this->liveSilenceDurationMs();
        $callerIdentity = self::resolveCallerIdentity($user);
        $systemInstruction = $this->buildVoiceSystemInstruction($audit, $user);
        $tools = $this->toolDeclarations();
        $verifySsl = (bool) config('services.gemini.verify_ssl', true);

        $createPayload = [
            'model' => $model,
            'store' => false,
            'system_instruction' => $systemInstruction,
            'tools' => $tools,
            'generation_config' => [
                'thinking_level' => $thinkingLevel,
                // Live Interactions v1beta schema: bilingual English + Urdu hints keep
                // real-time ASR (`output.transcript.*`) accurate during code-switching.
                'transcription_config' => [
                    'language_codes' => ['en-US', 'ur-PK'],
                ],
                // Relaxed auto VAD sensitivity reduces mid-sentence cutoffs during natural bilingual pauses.
                'audio_config' => [
                    'vad_mode' => 'auto',
                    'start_of_speech_sensitivity' => 'low',
                    'end_of_speech_sensitivity' => 'low',
                    'silence_duration_ms' => $silenceDurationMs,
                ],
                'speech_config' => [
                    [
                        'voice' => $voice,
                        'language' => $language,
                    ],
                ],
            ],
        ];

        try {
            // Step 1: Create Live Interaction (v1beta, store: false)
            $createResp = Http::connectTimeout(5)
                ->timeout(20)
                ->acceptJson()
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->when(! $verifySsl || app()->environment('local'), fn ($h) => $h->withoutVerifying())
                ->post(self::LIVE_INTERACTIONS_BASE . '/interactions', $createPayload);

            if (! $createResp->successful()) {
                $err = 'Failed to create Gemini Live interaction (HTTP ' . $createResp->status() . '): ' . Str::limit($createResp->body(), 240);
                Log::warning('GeminiLiveVoiceService create interaction failed.', ['status' => $createResp->status()]);

                return ['ok' => false, 'error' => $err];
            }

            $interactionId = trim((string) data_get($createResp->json(), 'id', ''));
            if ($interactionId === '') {
                return ['ok' => false, 'error' => 'Gemini Live interaction response did not include an interaction ID.'];
            }

            // Step 2: Mint short-lived interaction-scoped ephemeral auth token
            $tokenResp = Http::connectTimeout(5)
                ->timeout(15)
                ->acceptJson()
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->when(! $verifySsl || app()->environment('local'), fn ($h) => $h->withoutVerifying())
                ->post(self::LIVE_INTERACTIONS_BASE . "/interactions/{$interactionId}/auth_tokens", (object) []);

            if (! $tokenResp->successful()) {
                $err = 'Failed to mint Gemini Live ephemeral token (HTTP ' . $tokenResp->status() . '): ' . Str::limit($tokenResp->body(), 240);
                Log::warning('GeminiLiveVoiceService auth_token mint failed.', ['status' => $tokenResp->status()]);

                return ['ok' => false, 'error' => $err];
            }

            $tokenData = $tokenResp->json();
            $authToken = trim((string) ($tokenData['auth_token'] ?? ''));
            $expiresAt = $tokenData['expires_at'] ?? $tokenData['expire_time'] ?? null;

            if ($authToken === '') {
                return ['ok' => false, 'error' => 'Gemini Live auth_tokens endpoint returned an empty token.'];
            }

            $voiceSession = AiEaVoiceSession::create([
                'user_id' => $user?->id,
                'interaction_id' => $interactionId,
                'model' => $model,
                'voice_name' => $voice,
                'status' => AiEaVoiceSession::STATUS_ACTIVE,
                'transcript_json' => [],
                'tool_calls_json' => [],
                'started_at' => now(),
            ]);

            $this->geminiEa->recordLog(
                direction: AiEaLog::DIRECTION_OUT,
                channel: AiEaLog::CHANNEL_DM,
                modelUsed: $model,
                promptSummary: "Started Live Voice session #{$voiceSession->id} ({$voice}, {$interactionId})",
                responseSummary: 'Minted interaction-scoped ephemeral token for browser WebRTC.'
            );

            return [
                'ok' => true,
                'voice_session_id' => $voiceSession->id,
                'interaction_id' => $interactionId,
                'auth_token' => $authToken,
                'expires_at' => $expiresAt,
                'model' => $model,
                'voice_name' => $voice,
                'language' => $language,
                'thinking_level' => $thinkingLevel,
                'caller_name' => $callerIdentity['name'],
                'caller_role' => $callerIdentity['role'],
                'caller_speaker_label' => $callerIdentity['speaker_label'],
                'webrtc_url' => self::LIVE_INTERACTIONS_BASE . "/interactions/{$interactionId}:webrtc",
                'tool_endpoint' => route('ai-ea.voice.tool'),
                'complete_endpoint' => route('ai-ea.voice.complete', $voiceSession),
                'send_dm_endpoint' => route('ai-ea.voice.send-dm', $voiceSession),
                'create_ops_endpoint' => route('ai-ea.voice.create-ops', $voiceSession),
                'tools' => array_map(fn (array $t) => $t['name'], $tools),
            ];
        } catch (Throwable $e) {
            Log::warning('GeminiLiveVoiceService exception creating session.', [
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'error' => 'Could not establish Gemini Live voice session: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Execute an authorized Live Voice CRM tool call forwarded from the browser.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function executeTool(
        string $toolName,
        array $arguments = [],
        ?AiEaVoiceSession $session = null,
        ?User $actor = null
    ): array {
        $cleanTool = trim($toolName);

        try {
            $result = match ($cleanTool) {
                'get_live_ops_audit' => $this->toolGetLiveOpsAudit(),
                'get_branch_pulse' => $this->toolGetBranchPulse(
                    (string) ($arguments['branch'] ?? 'all'),
                    isset($arguments['range']) ? (string) $arguments['range'] : 'today'
                ),
                'get_staff_kpi_status' => $this->toolGetStaffKpiStatus(
                    isset($arguments['staff_name']) ? (string) $arguments['staff_name'] : null,
                    isset($arguments['month']) ? (string) $arguments['month'] : null
                ),
                'read_ea_management_threads' => $this->toolReadEaManagementThreads($arguments),
                'read_branch_complaints_and_evals' => $this->toolReadBranchComplaintsAndEvals((string) ($arguments['branch'] ?? 'all')),
                'read_social_leads' => app(EaLiveCrmReadService::class)->readSocialLeads(
                    period: (string) ($arguments['period'] ?? 'month'),
                    staffName: isset($arguments['staff_name']) ? (string) $arguments['staff_name'] : null,
                    platform: isset($arguments['platform']) ? (string) $arguments['platform'] : null
                ),
                'read_ad_leads' => app(EaLiveCrmReadService::class)->readAdLeadsByRange(
                    range: (string) ($arguments['range'] ?? 'today'),
                    branch: (string) ($arguments['branch'] ?? 'all')
                ),
                'read_bookings_and_calendar' => app(EaLiveCrmReadService::class)->readBookingsAndCalendar(
                    date: isset($arguments['date']) ? (string) $arguments['date'] : 'today',
                    branch: (string) ($arguments['branch'] ?? 'all'),
                    stylistName: isset($arguments['stylist_name']) ? (string) $arguments['stylist_name'] : null
                ),
                'read_branch_stock' => app(EaLiveCrmReadService::class)->readBranchStock(
                    branch: (string) ($arguments['branch'] ?? 'all'),
                    category: isset($arguments['category']) ? (string) $arguments['category'] : null
                ),
                'read_shift_schedules' => app(EaLiveCrmReadService::class)->readShiftSchedules(
                    date: isset($arguments['date']) ? (string) $arguments['date'] : 'today',
                    branch: (string) ($arguments['branch'] ?? 'all')
                ),
                'read_legal_tasks' => app(EaLiveCrmReadService::class)->readLegalTasks(
                    status: (string) ($arguments['status'] ?? 'open')
                ),
                'read_finance_and_eod' => app(EaLiveCrmReadService::class)->readFinanceAndEod(
                    branch: (string) ($arguments['branch'] ?? 'all'),
                    date: isset($arguments['date']) ? (string) $arguments['date'] : 'today'
                ),
                'read_ad_campaign_metrics' => app(EaLiveCrmReadService::class)->readAdCampaignMetrics(
                    workspace: (string) ($arguments['workspace'] ?? 'all'),
                    branch: (string) ($arguments['branch'] ?? 'all'),
                    region: (string) ($arguments['region'] ?? 'all')
                ),
                'read_daily_attendance_and_upsells' => app(EaLiveCrmReadService::class)->readDailyAttendanceAndUpsells(
                    date: isset($arguments['date']) ? (string) $arguments['date'] : 'today',
                    branch: (string) ($arguments['branch'] ?? 'all')
                ),
                'read_offers_and_services' => app(EaLiveCrmReadService::class)->readOffersAndServices(
                    query: isset($arguments['query']) ? (string) $arguments['query'] : null,
                    branch: (string) ($arguments['branch'] ?? 'all')
                ),
                'lookup_client' => app(EaLiveCrmReadService::class)->lookupClient(
                    query: (string) ($arguments['query'] ?? '')
                ),
                'read_retention_and_cancellations' => app(EaLiveCrmReadService::class)->readRetentionAndCancellations(
                    cancellationDays: isset($arguments['cancellation_days']) ? (int) $arguments['cancellation_days'] : 14,
                    freebieWindowDays: isset($arguments['freebie_window_days']) ? (int) $arguments['freebie_window_days'] : 7
                ),
                'read_rituals_ecommerce' => app(EaLiveCrmReadService::class)->readRitualsEcommerce(
                    region: (string) ($arguments['region'] ?? 'all')
                ),
                'read_content_schedule' => app(EaLiveCrmReadService::class)->readContentSchedule(
                    days: isset($arguments['days']) ? (int) $arguments['days'] : 7,
                    brand: (string) ($arguments['brand'] ?? 'all')
                ),
                'read_lead_queue_details' => app(EaLiveCrmReadService::class)->readLeadQueueDetails(
                    bucket: (string) ($arguments['bucket'] ?? 'overdue'),
                    agentName: isset($arguments['agent_name']) ? (string) $arguments['agent_name'] : null
                ),
                'read_expiring_documents' => app(EaLiveCrmReadService::class)->readExpiringDocuments(
                    horizonDays: isset($arguments['horizon_days']) ? (int) $arguments['horizon_days'] : 60,
                    scope: (string) ($arguments['scope'] ?? 'all')
                ),
                'read_historical_kpis_and_qa' => app(EaLiveCrmReadService::class)->readHistoricalKpisAndQa(
                    staffName: isset($arguments['staff_name']) ? (string) $arguments['staff_name'] : null,
                    month: isset($arguments['month']) ? (string) $arguments['month'] : null,
                    comparePreviousMonth: isset($arguments['compare_previous_month'])
                        ? filter_var($arguments['compare_previous_month'], FILTER_VALIDATE_BOOLEAN)
                        : true
                ),
                'create_ea_management_thread' => $this->toolCreateEaManagementThread($arguments, $actor),
                'update_ea_thread' => $this->toolUpdateEaThread($arguments, $actor),
                default => [
                    'ok' => false,
                    'error' => "Unsupported voice tool: {$cleanTool}",
                ],
            };
        } catch (\Throwable $e) {
            Log::error('Live Voice EA tool execution threw an exception; returning structured error to Gemini.', [
                'tool' => $cleanTool,
                'args' => $this->scrubSensitiveData($arguments),
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            $result = [
                'ok' => false,
                'tool' => $cleanTool,
                'error' => true,
                'exception' => class_basename($e),
                'message' => 'Temporarily unable to read ' . $cleanTool . ' (' . class_basename($e) . '). Acknowledge this gap honestly instead of guessing.',
            ];
        }

        $scrubbed = $this->scrubSensitiveData($result);

        if ($session) {
            $calls = is_array($session->tool_calls_json) ? $session->tool_calls_json : [];
            $calls[] = [
                'name' => $cleanTool,
                'args' => $this->scrubSensitiveData($arguments),
                'ok' => (bool) ($scrubbed['ok'] ?? true),
                'summary' => Str::limit((string) ($scrubbed['spoken_summary'] ?? $scrubbed['message'] ?? $cleanTool), 180),
                'ts' => now(OpsAuditService::TIMEZONE)->format('H:i:s'),
            ];
            $session->update(['tool_calls_json' => array_slice($calls, -40)]);
        }

        return $scrubbed;
    }

    /**
     * Save final transcript without truncation, generate executive call summary + action items
     * attributed to the actual logged-in admin, and mark session completed.
     *
     * @param  list<array<string, mixed>>  $transcript
     */
    public function finalizeSession(
        AiEaVoiceSession $session,
        array $transcript,
        int $durationSeconds = 0,
        string $status = AiEaVoiceSession::STATUS_COMPLETED,
        ?User $actor = null
    ): AiEaVoiceSession {
        $session->loadMissing('user');
        $callerIdentity = self::resolveCallerIdentity($actor ?? $session->user);
        $callerSpeakerLabel = $callerIdentity['speaker_label'];
        $modelSpeakerLabel = ($session->voice_name ?: 'Nika') . ' (Laleen EA)';

        $cleanTranscript = [];
        foreach ($transcript as $item) {
            if (! is_array($item)) {
                continue;
            }
            $rawText = $item['text'] ?? $item['transcript'] ?? '';
            $text = is_scalar($rawText) ? trim(preg_replace('/\s+/u', ' ', (string) $rawText) ?? '') : '';
            if ($text === '') {
                continue;
            }
            $rawSource = $item['source'] ?? $item['speaker'] ?? 'user';
            $sourceLower = strtolower(is_scalar($rawSource) ? trim((string) $rawSource) : 'user');
            $source = in_array($sourceLower, ['model', 'assistant', 'nika', 'laleen ea', 'ai'], true) ? 'model' : 'user';
            $ts = isset($item['ts']) && is_scalar($item['ts']) ? (string) $item['ts'] : null;

            $lastIdx = count($cleanTranscript) - 1;
            if ($lastIdx >= 0 && $cleanTranscript[$lastIdx]['source'] === $source) {
                $cleanTranscript[$lastIdx]['text'] .= ' ' . $text;
            } else {
                $cleanTranscript[] = [
                    'source' => $source,
                    'speaker' => $source === 'model' ? $modelSpeakerLabel : $callerSpeakerLabel,
                    'text' => $text,
                    'ts' => $ts,
                ];
            }
        }

        $safeStatus = in_array($status, [
            AiEaVoiceSession::STATUS_COMPLETED,
            AiEaVoiceSession::STATUS_CANCELLED,
            AiEaVoiceSession::STATUS_FAILED,
        ], true) ? $status : AiEaVoiceSession::STATUS_COMPLETED;

        $summaryResult = $this->geminiEa->generateCallOrMeetingSummary(
            kind: 'voice call',
            title: 'Live Voice Call with ' . ($session->voice_name ?: 'Nika') . ' & ' . $callerIdentity['name'] . ' (' . now(OpsAuditService::TIMEZONE)->format('j M, g:i A') . ')',
            transcript: $cleanTranscript,
            channel: AiEaLog::CHANNEL_DM,
            callerName: $callerIdentity['name'],
            callerRole: $callerIdentity['role']
        );

        $sanitizedActions = GeminiEaService::sanitizeExtractedActionItems((array) ($summaryResult['action_items'] ?? []));

        // Persist up to 2 high-signal durable executive memories extracted from the voice call
        $extractedMemories = (array) ($summaryResult['executive_memories'] ?? []);
        if (! empty($extractedMemories)) {
            app(EaExecutiveMemoryService::class)->storeSanitizedMemories(
                rawItems: $extractedMemories,
                source: EaExecutiveMemory::SOURCE_LIVE_VOICE,
                maxItems: EaExecutiveMemoryService::MAX_EXTRACTED_PER_SESSION
            );
        }

        $session->update([
            'status' => $safeStatus,
            'transcript_json' => $cleanTranscript,
            'summary' => $summaryResult['summary'],
            'action_items_json' => $sanitizedActions,
            'duration_seconds' => max(0, $durationSeconds),
            'ended_at' => now(),
        ]);

        return $session->fresh();
    }

    /**
     * Send a saved Live Voice Session summary & action items directly to Owner DM on Telegram.
     *
     * @return array{ok: bool, error: string|null}
     */
    public function sendSummaryToOwnerDm(AiEaVoiceSession $session): array
    {
        $config = TelegramConfig::current();
        if (! $config->owner_chat_id) {
            return ['ok' => false, 'error' => 'Owner Chat ID is not bound in @Laleen_bot Console yet.'];
        }

        $summary = trim((string) ($session->summary ?? ''));
        if ($summary === '') {
            $summary = 'Live voice call completed (' . $session->formattedDuration() . ').';
        }

        $metaLine = 'Voice: ' . ($session->voice_name ?: 'Nika')
            . ' (' . ($session->model ?: 'gemini-live-1') . ')'
            . ' · Duration: ' . $session->formattedDuration();

        $html = $this->geminiEa->formatSummaryForTelegramHtml(
            kind: 'voice',
            title: 'Live Voice Session #' . $session->id,
            summary: $summary,
            actionItems: is_array($session->action_items_json) ? $session->action_items_json : [],
            metaLine: $metaLine,
            transcript: is_array($session->transcript_json) ? $session->transcript_json : []
        );

        $res = $this->telegram->sendMessage($config->owner_chat_id, $html);
        if ($res['ok']) {
            $session->update(['sent_to_owner_at' => now()]);
        }

        return ['ok' => $res['ok'], 'error' => $res['error']];
    }

    /**
     * Route a voice session's extracted action items directly into the CRM EA Management Inbox
     * (`ea_management_threads`, idempotent per item — legacy Ops Tracker retired).
     *
     * @return array{ok: bool, created_count: int, task_ids: list<int>, thread_ids: list<int>}
     */
    public function createOpsTasksFromSession(AiEaVoiceSession $session): array
    {
        $items = is_array($session->action_items_json) ? $session->action_items_json : [];
        if (empty($items) || ! Schema::hasTable('ea_management_threads')) {
            return ['ok' => true, 'created_count' => 0, 'task_ids' => [], 'thread_ids' => []];
        }

        $creator = app(EaManagementThreadCreator::class);
        $createdIds = [];

        foreach ($items as $idx => $item) {
            if (! is_array($item) || ! empty($item['ea_thread_id']) || ! empty($item['ops_task_id'])) {
                continue;
            }
            $title = trim((string) ($item['title'] ?? ''));
            $owner = trim((string) ($item['owner'] ?? ''));
            if ($title === '' || $owner === '') {
                continue;
            }

            $res = $creator->create(
                staffName: $owner,
                title: $title,
                directive: "Action item from Live Voice Session #{$session->id}: {$title}.",
                deadlineRaw: trim((string) ($item['deadline'] ?? '48h')) ?: '48h',
                categoryRaw: EaManagementThread::CATEGORY_OPS_TASK,
                priorityRaw: strtolower(trim((string) ($item['priority'] ?? 'normal'))) === 'urgent'
                    ? EaManagementThread::PRIORITY_HIGH
                    : EaManagementThread::PRIORITY_NORMAL,
                sourceLabel: "Live Voice Session #{$session->id}",
                modelUsed: 'live-voice:post-call-ea-inbox'
            );

            if (! empty($res['ok']) && ! empty($res['thread_id'])) {
                $tid = (int) $res['thread_id'];
                $items[$idx]['ea_thread_id'] = $tid;
                $items[$idx]['ops_task_id'] = $tid;
                $createdIds[] = $tid;
            }
        }

        if (! empty($createdIds)) {
            $session->update(['action_items_json' => $items]);
        }

        return [
            'ok' => true,
            'created_count' => count($createdIds),
            'task_ids' => $createdIds,
            'thread_ids' => $createdIds,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function toolGetLiveOpsAudit(): array
    {
        $audit = $this->auditService->runFullAudit();
        $concise = $this->buildConciseVoiceSnapshot($audit);

        return [
            'ok' => true,
            'spoken_summary' => 'Loaded full live operations audit across Ops Tracker, chat leads, dual-brand content execution, offers, and branches.',
            'audit' => $concise,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function toolGetBranchPulse(string $branch = 'all', string $range = 'today'): array
    {
        $norm = strtolower(trim($branch));
        if (str_contains($norm, 'wakrah')) {
            $norm = 'wakrah';
        } elseif (str_contains($norm, 'airport')) {
            $norm = 'old_airport';
        } else {
            $norm = 'all';
        }

        $nowQatar = Carbon::now(OpsAuditService::TIMEZONE);
        $opHours = OpsAuditService::operatingHoursContext($nowQatar);
        $audit = $this->auditService->runFullAudit($nowQatar);
        $pipe = $audit['branch_and_kpi_pipeline'] ?? [];
        $todayBookings = $pipe['today_bookings'] ?? [];
        $yesterdayBookings = $pipe['yesterday_bookings'] ?? [];
        $yesterdayEod = $pipe['yesterday_blind_eod'] ?? [];
        $adLeadsData = app(EaLiveCrmReadService::class)->readAdLeadsByRange($range, $norm, $nowQatar);

        $branches = $norm === 'all'
            ? $todayBookings
            : [$norm => $todayBookings[$norm] ?? []];

        $yesterdayFiltered = $norm === 'all'
            ? $yesterdayBookings
            : [$norm => $yesterdayBookings[$norm] ?? []];

        $posCheckoutsEnabled = CrmOperationalBible::isSalonFloorPosCheckoutsEnabled();
        $diagnosticNotes = [];

        if (! $posCheckoutsEnabled) {
            $diagnosticNotes[] = 'Standing Owner Directive: Salon floor POS checkouts are NOT yet rolled out in Laleen-CRM. Exclude POS checkout completion and unpaid checkout alerts from Branch Manager (Ahana/Rhea) reporting; keep Ahana and Rhea actively tracked on Weekly Staff Evaluations, 48h Complaints SLA, and Branch Stock Health.';
        }

        if ($opHours['is_pre_opening']) {
            // PRE-OPENING GUARD (< 10:00 AM AST): NEVER flag today's 0 QAR POS or 0 paid checkouts as a front-desk failure.
            $diagnosticNotes[] = $posCheckoutsEnabled
                ? "Pre-opening ({$opHours['current_time_ast']} — salons open at 10:00 AM AST): 0 QAR POS revenue today is expected while salons are closed; POS/EOD scrutiny pivoted to yesterday ({$opHours['yesterday_date']})."
                : "Pre-opening ({$opHours['current_time_ast']} — salons open at 10:00 AM AST): salons are closed; focus on yesterday's ({$opHours['yesterday_date']}) Blind EOD, Weekly Staff Evaluations, 48h Complaints SLA, and Branch Stock Health.";

            foreach ($yesterdayFiltered as $bKey => $yData) {
                $yLabel = (string) ($yData['branch_label'] ?? $bKey);
                $yTotal = (int) ($yData['total_bookings'] ?? 0);
                $yUnpaid = (int) ($yData['unpaid_count'] ?? 0);
                $yUnpaidQar = round((float) ($yData['unpaid_revenue_qar'] ?? 0), 2);
                $yEodRow = $yesterdayEod['by_branch'][$bKey] ?? null;

                if (is_array($yEodRow) && empty($yEodRow['submitted'])) {
                    $diagnosticNotes[] = "{$yLabel} is missing yesterday's ({$opHours['yesterday_date']}) Blind EOD Close submission.";
                }
                if ($posCheckoutsEnabled && $yTotal > 0 && $yUnpaid > 0) {
                    $diagnosticNotes[] = "{$yLabel} has {$yUnpaid} unpaid booking(s) (" . number_format($yUnpaidQar, 0) . " QAR) still unclosed from yesterday ({$opHours['yesterday_date']}).";
                }
            }
        } elseif ($posCheckoutsEnabled) {
            foreach ($branches as $bKey => $bData) {
                $total = (int) ($bData['total_bookings'] ?? 0);
                $paid = (int) ($bData['paid_count'] ?? 0);
                $unpaid = (int) ($bData['unpaid_count'] ?? max(0, $total - $paid));
                if ($total > 0 && $paid === 0) {
                    $diagnosticNotes[] = ($bData['branch_label'] ?? $bKey) . " has {$total} bookings today with 0 paid logged — likely front desk missed POS checkout logging, not zero revenue.";
                } elseif ($unpaid > 0) {
                    $diagnosticNotes[] = ($bData['branch_label'] ?? $bKey) . " has {$unpaid} bookings still awaiting POS paid checkout.";
                }
            }
        }

        $branchEvalFindings = app(EaLiveCrmReadService::class)->readBranchEvaluationFindings($norm, 4, $nowQatar);

        return [
            'ok' => true,
            'branch_filter' => $norm,
            'range_filter' => $adLeadsData['range'] ?? 'today',
            'date' => $audit['meta']['date'] ?? $nowQatar->toDateString(),
            'operating_hours' => $opHours,
            'salon_floor_pos_checkouts_enabled' => $posCheckoutsEnabled,
            'branches' => $branches,
            'yesterday_branches' => $yesterdayFiltered,
            'yesterday_blind_eod' => $yesterdayEod,
            'ad_leads_selected' => $adLeadsData['selected'] ?? [],
            'ad_leads_today' => $adLeadsData['today'] ?? [],
            'ad_attribution_14d' => $adLeadsData['rolling_14d'] ?? ($pipe['ad_attribution_14d'] ?? []),
            'evaluations_recent_7d' => $pipe['evaluations_recent_7d'] ?? [],
            'branch_evaluation_findings' => $branchEvalFindings['by_branch'] ?? [],
            'diagnostics' => $diagnosticNotes,
            'spoken_summary' => $opHours['is_pre_opening']
                ? ($posCheckoutsEnabled
                    ? 'Pre-opening (salons open at 10:00 AM AST): pivoted branch pulse to yesterday\'s Blind EOD and POS paid gaps plus overnight ad leads for ' . ($norm === 'all' ? 'both branches' : $norm) . '.'
                    : 'Pre-opening (salons open at 10:00 AM AST): loaded branch bookings, yesterday\'s Blind EOD, evaluations, and ad leads for ' . ($norm === 'all' ? 'both branches' : $norm) . ' (salon floor POS checkouts offline).')
                : ($posCheckoutsEnabled
                    ? 'Loaded live branch bookings, paid checkout status, branch evaluation findings, and ad leads (' . ($adLeadsData['range'] ?? 'today') . ' + 14d) for ' . ($norm === 'all' ? 'both branches' : $norm) . '.'
                    : 'Loaded live branch bookings, branch evaluation findings, and ad leads (' . ($adLeadsData['range'] ?? 'today') . ' + 14d) for ' . ($norm === 'all' ? 'both branches' : $norm) . ' (salon floor POS checkouts offline).'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function toolGetStaffKpiStatus(?string $staffName = null, ?string $month = null): array
    {
        $nowQatar = Carbon::now(OpsAuditService::TIMEZONE);
        $response = app(EaRosterAndKpiTelemetryService::class)->buildStaffKpiResponse(
            staffName: $staffName,
            asOfQatar: $nowQatar,
            month: $month
        );

        $allThreads = Schema::hasTable('ea_management_threads')
            ? EaManagementThread::query()->production()->with('staffUser:id,name')->get()
            : collect();

        $monthStart = $nowQatar->copy()->startOfMonth()->startOfDay();
        $hasFilter = trim((string) ($staffName ?? '')) !== '';
        $enriched = [];

        foreach ((array) ($response['staff_kpis'] ?? []) as $entry) {
            $memberName = trim((string) ($entry['name'] ?? ''));
            if ($this->isLegacyRetiredName($memberName)) {
                continue;
            }

            $inboxStats = $this->computeEaInboxCountsForName($allThreads, $memberName, $nowQatar, $monthStart);
            $entry['ea_inbox_open'] = $inboxStats['open'];
            $entry['ea_inbox_overdue'] = $inboxStats['overdue'];
            $entry['ea_inbox_resolved_mtd'] = $inboxStats['resolved_mtd'];
            if ($hasFilter) {
                $entry['active_ea_inbox_titles'] = $inboxStats['open_titles'];
            }

            $enriched[] = $entry;
        }

        $response['staff_kpis'] = $enriched;
        $response['active_team_count'] = count($enriched);

        return $response;
    }

    /**
     * Tool: `read_ea_management_threads` — read live production CRM EA Management Inbox threads.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function toolReadEaManagementThreads(array $arguments = []): array
    {
        $nowQatar = Carbon::now(OpsAuditService::TIMEZONE);
        $staffFilter = strtolower(trim((string) ($arguments['staff_name'] ?? '')));
        $rawStatus = strtolower(trim((string) ($arguments['status'] ?? 'active')));
        $allowedStatuses = ['active', 'action_required', 'awaiting_verification', 'escalated', 'resolved', 'all'];
        $statusFilter = in_array($rawStatus, $allowedStatuses, true) ? $rawStatus : 'active';

        if (! Schema::hasTable('ea_management_threads')) {
            return [
                'ok' => true,
                'counts_by_status' => [
                    'action_required' => 0,
                    'awaiting_verification' => 0,
                    'escalated' => 0,
                    'resolved_today' => 0,
                ],
                'threads' => [],
                'spoken_summary' => 'No active EA Management inbox threads found.',
            ];
        }

        $todayStartUtc = $nowQatar->copy()->startOfDay()->utc();
        $counts = [
            'action_required' => EaManagementThread::query()->where('is_test', false)->where('status', EaManagementThread::STATUS_ACTION_REQUIRED)->count(),
            'awaiting_verification' => EaManagementThread::query()->where('is_test', false)->where('status', EaManagementThread::STATUS_AWAITING_VERIFICATION)->count(),
            'escalated' => EaManagementThread::query()->where('is_test', false)->where('status', EaManagementThread::STATUS_ESCALATED)->count(),
            'resolved_today' => EaManagementThread::query()->where('is_test', false)->where('status', EaManagementThread::STATUS_RESOLVED)->where('updated_at', '>=', $todayStartUtc)->count(),
        ];

        $query = EaManagementThread::query()
            ->with([
                'staffUser:id,name,role',
                'messages' => fn ($q) => $q->latest('id')->limit(1),
            ])
            ->where('is_test', false)
            ->orderByRaw("CASE status WHEN 'escalated' THEN 0 WHEN 'action_required' THEN 1 WHEN 'awaiting_verification' THEN 2 ELSE 3 END ASC")
            ->orderByDesc('updated_at');

        if ($statusFilter === 'active') {
            $query->whereIn('status', [
                EaManagementThread::STATUS_ACTION_REQUIRED,
                EaManagementThread::STATUS_AWAITING_VERIFICATION,
                EaManagementThread::STATUS_ESCALATED,
            ]);
        } elseif ($statusFilter !== 'all') {
            $query->where('status', $statusFilter);
        }

        $rows = $query->limit(40)->get();
        $threads = [];

        foreach ($rows as $t) {
            $staffName = trim((string) ($t->staffUser?->name ?: 'Unassigned'));
            if ($this->isLegacyRetiredName($staffName)) {
                continue;
            }
            if ($staffFilter !== '' && ! str_contains(strtolower($staffName), $staffFilter)) {
                continue;
            }

            $latestMsg = $t->messages->first();
            $dueQatar = $t->due_at ? $t->due_at->copy()->timezone(OpsAuditService::TIMEZONE) : null;
            $isOverdue = $dueQatar !== null
                && $t->status !== EaManagementThread::STATUS_RESOLVED
                && $dueQatar->lte($nowQatar);

            $threads[] = [
                'id' => (int) $t->id,
                'staff_name' => $staffName,
                'category' => (string) $t->category,
                'title' => (string) $t->title,
                'status' => (string) $t->status,
                'priority' => (string) ($t->priority ?: 'normal'),
                'due_at' => $dueQatar ? $dueQatar->format('d M, g:i A') . ' AST' : null,
                'is_overdue' => $isOverdue,
                'escalation_reason' => $t->escalation_reason ? Str::limit((string) $t->escalation_reason, 140) : null,
                'last_message_sender' => $latestMsg?->sender_type,
                'last_message_preview' => $latestMsg ? Str::limit(trim((string) $latestMsg->body), 160) : null,
            ];
        }

        $threads = array_slice($threads, 0, 20);

        return [
            'ok' => true,
            'filters' => [
                'staff_name' => $staffFilter !== '' ? $staffFilter : 'all',
                'status' => $statusFilter,
            ],
            'counts_by_status' => $counts,
            'matched_count' => count($threads),
            'threads' => $threads,
            'spoken_summary' => "Loaded " . count($threads) . " CRM EA Management inbox " . Str::plural('thread', count($threads)) . " ({$counts['escalated']} escalated, {$counts['action_required']} action required, {$counts['awaiting_verification']} awaiting verification).",
        ];
    }

    /**
     * Tool: `read_branch_complaints_and_evals` — read open branch complaints (with ages) and current-week Mon–Tue staff evaluations.
     *
     * @return array<string, mixed>
     */
    protected function toolReadBranchComplaintsAndEvals(string $branch = 'all'): array
    {
        $norm = strtolower(trim($branch));
        if (str_contains($norm, 'wakrah')) {
            $norm = 'wakrah';
        } elseif (str_contains($norm, 'airport')) {
            $norm = 'old_airport';
        } else {
            $norm = 'all';
        }

        $nowQatar = Carbon::now(OpsAuditService::TIMEZONE);
        $monthStart = $nowQatar->copy()->startOfMonth()->startOfDay();
        $monthEnd = $nowQatar->copy()->endOfDay();
        $currentMonday = $nowQatar->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $currentMondayStr = $currentMonday->toDateString();
        $currentSundayStr = $currentMonday->copy()->endOfWeek(Carbon::SUNDAY)->toDateString();

        $managers = app(EaRosterAndKpiTelemetryService::class)->activeBranchManagers($nowQatar);
        $scorecardSvc = app(StaffKpiScorecardService::class);
        $targetBranches = $norm === 'all' ? ['old_airport', 'wakrah'] : [$norm];
        $branchesOut = [];
        $allOpenSummaries = [];
        $totalOpenComplaints = 0;

        foreach ($targetBranches as $bKey) {
            $branchLabel = $bKey === 'wakrah' ? 'Al Wakrah' : 'Old Airport';
            $managerName = $bKey === 'wakrah' ? $managers['al_wakrah'] : $managers['old_airport'];
            $aliases = $bKey === 'wakrah' ? ['wakrah', 'al_wakrah', 'Al Wakrah'] : ['old_airport', 'Old Airport'];

            $cmpMetrics = $scorecardSvc->computeBranchComplaintSlaMetrics($bKey, $monthStart, $monthEnd, true);
            $openTickets = [];

            if (Schema::hasTable('staff_complaints')) {
                $openRows = StaffComplaint::query()
                    ->with('staffMembers:id,name', 'notices:id,complaint_id')
                    ->whereIn('branch', $aliases)
                    ->whereNull('resolved_at')
                    ->whereNull('is_staff_mistake')
                    ->orderBy('complaint_date')
                    ->orderBy('id')
                    ->limit(15)
                    ->get();

                foreach ($openRows as $c) {
                    if ($c->notices->isNotEmpty()) {
                        continue;
                    }
                    $cDateStr = $c->complaint_date
                        ? Carbon::parse($c->complaint_date, OpsAuditService::TIMEZONE)->toDateString()
                        : ($c->created_at ? $c->created_at->copy()->timezone(OpsAuditService::TIMEZONE)->toDateString() : $nowQatar->toDateString());
                    $startAt = filled($c->complaint_time)
                        ? Carbon::parse($cDateStr . ' ' . trim((string) $c->complaint_time), OpsAuditService::TIMEZONE)
                        : ($c->created_at ? $c->created_at->copy()->timezone(OpsAuditService::TIMEZONE) : Carbon::parse($cDateStr, OpsAuditService::TIMEZONE)->startOfDay());
                    $ageHours = max(0, (int) floor($startAt->diffInMinutes($nowQatar, false) / 60));
                    $daysOpen = round($ageHours / 24, 1);

                    $whatHappenedRaw = trim((string) ($c->what_happened ?: ($c->description ?? '')));
                    $whatHappenedSnippet = $whatHappenedRaw !== ''
                        ? Str::limit(preg_replace('/\s+/', ' ', $whatHappenedRaw) ?? $whatHappenedRaw, 140)
                        : null;
                    $correctiveRaw = trim((string) ($c->corrective_action ?? ''));
                    $correctiveSnippet = $correctiveRaw !== ''
                        ? Str::limit(preg_replace('/\s+/', ' ', $correctiveRaw) ?? $correctiveRaw, 120)
                        : null;

                    $openTickets[] = [
                        'id' => (int) $c->id,
                        'branch' => $branchLabel,
                        'date' => $cDateStr,
                        'age_hours' => $ageHours,
                        'days_open' => $daysOpen,
                        'breaching_48h' => $ageHours > StaffKpiScorecardService::LADEN_COMPLAINT_SLA_HOURS,
                        'carried_over' => $cDateStr < $monthStart->toDateString(),
                        'category' => (string) ($c->category ?: 'General'),
                        'customer_name' => (string) ($c->customer_name ?: 'Client'),
                        'staff_involved' => $c->staffMembers->pluck('name')->values()->all(),
                        'what_happened' => $whatHappenedSnippet,
                        'corrective_action' => $correctiveSnippet,
                        'summary' => $whatHappenedSnippet ?? '',
                    ];

                    $allOpenSummaries[] = [
                        'id' => (int) $c->id,
                        'branch' => $branchLabel,
                        'category' => (string) ($c->category ?: 'General'),
                        'days_open' => $daysOpen,
                        'age_hours' => $ageHours,
                        'what_happened' => $whatHappenedSnippet,
                        'corrective_action' => $correctiveSnippet,
                        '_sort_date' => $cDateStr,
                    ];
                }

                usort($openTickets, static function (array $a, array $b): int {
                    return ($b['age_hours'] <=> $a['age_hours'])
                        ?: ($a['date'] <=> $b['date'])
                        ?: ($a['id'] <=> $b['id']);
                });
            }

            $totalOpenComplaints += (int) ($cmpMetrics['open_complaints_count'] ?? 0);

            // Current-week Mon–Tue staff evaluations status
            $eligibleStaff = Schema::hasTable('staff')
                ? Staff::salonEvaluatable($bKey, $currentMondayStr)->orderBy('name')->get(['id', 'name'])
                : collect();
            $eligibleIds = $eligibleStaff->pluck('id')->map(fn ($id) => (int) $id)->all();

            $evaluatedThisWeekIds = [];
            if (! empty($eligibleIds) && Schema::hasTable('kpi_staff_evaluations')) {
                $evaluatedThisWeekIds = KpiStaffEvaluation::query()
                    ->where('branch', $bKey)
                    ->whereIn('staff_id', $eligibleIds)
                    ->whereDate('evaluation_date', '>=', $currentMondayStr)
                    ->whereDate('evaluation_date', '<=', $currentSundayStr)
                    ->pluck('staff_id')
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->all();
            }

            $missingNames = $eligibleStaff
                ->reject(fn (Staff $s) => in_array((int) $s->id, $evaluatedThisWeekIds, true))
                ->pluck('name')
                ->values()
                ->all();

            $evalWindowState = ($nowQatar->isMonday() || $nowQatar->isTuesday())
                ? 'Mon–Tue submission window open (locks permanently Wed 00:00 AST)'
                : 'Current week locked (past Wed 00:00 AST)';

            $branchesOut[$bKey] = [
                'branch' => $bKey,
                'branch_label' => $branchLabel,
                'manager' => $managerName,
                'complaints' => [
                    'open_count' => (int) ($cmpMetrics['open_complaints_count'] ?? 0),
                    'carried_over_open_count' => (int) ($cmpMetrics['carried_over_open_complaints_count'] ?? 0),
                    'total_mtd_count' => (int) ($cmpMetrics['total_complaints_count'] ?? 0),
                    'oldest_open_age_hours' => (int) ($cmpMetrics['oldest_open_age_hours'] ?? 0),
                    'sla_pct' => (float) ($cmpMetrics['complaint_sla_pct'] ?? 100.0),
                    'sla_passing' => (bool) ($cmpMetrics['complaint_passing'] ?? true),
                    'open_tickets' => $openTickets,
                ],
                'weekly_staff_evaluations' => [
                    'week_of_monday' => $currentMondayStr,
                    'expected_this_week' => count($eligibleIds),
                    'completed_this_week' => count($evaluatedThisWeekIds),
                    'missing_staff_names' => $missingNames,
                    'all_submitted_this_week' => count($eligibleIds) > 0 && empty($missingNames),
                    'window_status' => $evalWindowState,
                ],
            ];
        }

        usort($allOpenSummaries, static function (array $a, array $b): int {
            return ($b['age_hours'] <=> $a['age_hours'])
                ?: ($a['_sort_date'] <=> $b['_sort_date'])
                ?: ($a['id'] <=> $b['id']);
        });

        $oldestOpenComplaints = array_map(
            static function (array $item): array {
                unset($item['_sort_date']);

                return $item;
            },
            array_slice($allOpenSummaries, 0, 5)
        );

        $branchEvalFindings = app(EaLiveCrmReadService::class)->readBranchEvaluationFindings($norm, 6, $nowQatar);
        foreach ($targetBranches as $bKey) {
            if (isset($branchesOut[$bKey])) {
                $branchesOut[$bKey]['branch_evaluations'] = $branchEvalFindings['by_branch'][$bKey] ?? null;
            }
        }

        return [
            'ok' => true,
            'branch_filter' => $norm,
            'as_of' => $nowQatar->format('D, j M Y · g:i A') . ' AST',
            'branches' => $branchesOut,
            'oldest_open_complaints' => $oldestOpenComplaints,
            'recent_branch_evaluations' => $branchEvalFindings['recent_evaluations'] ?? [],
            'spoken_summary' => "Loaded live branch complaints ({$totalOpenComplaints} open), weekly Mon–Tue staff evaluations, and " . count($branchEvalFindings['recent_evaluations'] ?? []) . ' branch mystery-shopper evaluation findings for ' . ($norm === 'all' ? 'both branches' : $norm) . '.',
        ];
    }

    /**
     * Tool: `create_ea_management_thread` — open a tracked deliverable/deadline directly inside
     * the staff member's CRM `EA Management` Inbox (primary single hub replacing duplicate Ops Tracker items).
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function toolCreateEaManagementThread(array $arguments, ?User $actor = null): array
    {
        $staffName = trim((string) ($arguments['staff_name'] ?? ($arguments['owner'] ?? ($arguments['assigned_to'] ?? ''))));
        $title = trim((string) ($arguments['title'] ?? ''));

        if ($staffName === '' || $title === '') {
            return [
                'ok' => false,
                'error' => 'staff_name and a concrete deliverable title are required to open an EA Management Inbox thread.',
            ];
        }

        $confirmed = filter_var($arguments['confirmed_by_owner'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (! $confirmed) {
            return [
                'ok' => false,
                'requires_confirmation' => true,
                'message' => 'Owner confirmation required: verbally confirm the staff member, deliverable title, and deadline with Afnan before calling create_ea_management_thread with confirmed_by_owner=true.',
                'pending_draft' => [
                    'staff_name' => $staffName,
                    'title' => $title,
                    'deadline' => trim((string) ($arguments['deadline'] ?? '')) ?: 'Tomorrow, 10:00 AM AST',
                    'category' => trim((string) ($arguments['category'] ?? EaManagementThread::CATEGORY_OPS_TASK)) ?: EaManagementThread::CATEGORY_OPS_TASK,
                    'priority' => trim((string) ($arguments['priority'] ?? EaManagementThread::PRIORITY_HIGH)) ?: EaManagementThread::PRIORITY_HIGH,
                ],
            ];
        }

        $noDeadline = filter_var($arguments['no_deadline'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $deadlineRaw = $noDeadline ? '' : trim((string) ($arguments['deadline'] ?? ''));

        return app(EaManagementThreadCreator::class)->create(
            staffName: $staffName,
            title: $title,
            directive: trim((string) ($arguments['directive'] ?? ($arguments['notes'] ?? ''))),
            deadlineRaw: $deadlineRaw,
            categoryRaw: trim((string) ($arguments['category'] ?? EaManagementThread::CATEGORY_OPS_TASK)),
            priorityRaw: trim((string) ($arguments['priority'] ?? EaManagementThread::PRIORITY_HIGH)),
            sourceLabel: 'Live Voice (' . ($actor?->name ?: 'Owner') . ')',
            modelUsed: 'live-voice:create_ea_management_thread',
            allowNoDeadline: $noDeadline,
            allowOwnerRecipient: true,
            actor: $actor
        );
    }

    /**
     * Tool: `update_ea_thread` — append revised instructions / deadline to an existing open EA Management Inbox thread
     * instead of creating a duplicate thread during the same call session.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function toolUpdateEaThread(array $arguments, ?User $actor = null): array
    {
        $threadId = isset($arguments['thread_id']) && is_numeric($arguments['thread_id'])
            ? (int) $arguments['thread_id']
            : null;
        $staffName = trim((string) ($arguments['staff_name'] ?? ($arguments['owner'] ?? '')));
        $instructions = trim((string) ($arguments['instructions'] ?? ($arguments['directive'] ?? ($arguments['notes'] ?? ''))));
        $title = isset($arguments['title']) ? trim((string) $arguments['title']) : null;
        $deadline = trim((string) ($arguments['deadline'] ?? ''));
        $priority = isset($arguments['priority']) ? trim((string) $arguments['priority']) : null;

        if ($instructions === '' && ($title === null || $title === '') && $deadline === '') {
            return [
                'ok' => false,
                'error' => 'Provide updated instructions, title, or deadline to update an existing EA Management thread.',
            ];
        }

        $confirmed = filter_var($arguments['confirmed_by_owner'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (! $confirmed) {
            return [
                'ok' => false,
                'requires_confirmation' => true,
                'message' => 'Owner confirmation required: verbally confirm the thread update before calling update_ea_thread with confirmed_by_owner=true.',
                'pending_update' => [
                    'thread_id' => $threadId,
                    'staff_name' => $staffName !== '' ? $staffName : null,
                    'instructions' => $instructions,
                    'deadline' => $deadline !== '' ? $deadline : null,
                ],
            ];
        }

        return app(EaManagementThreadCreator::class)->updateThread(
            threadId: $threadId,
            instructions: $instructions,
            staffName: $staffName !== '' ? $staffName : null,
            title: $title !== '' ? $title : null,
            deadlineRaw: $deadline,
            priorityRaw: $priority !== '' ? $priority : null,
            sourceLabel: 'Live Voice (' . ($actor?->name ?: 'Owner') . ')',
            modelUsed: 'live-voice:update_ea_thread',
            allowOwnerRecipient: true,
            actor: $actor
        );
    }

    /**
     * Build a concise, token-efficient digest of the live audit for voice call initialization.
     * Includes Afnan's live 50/50 Dual-Brand Social Media Editor scorecard and excludes retired legacy users.
     *
     * @param  array<string, mixed>  $audit
     * @return array<string, mixed>
     */
    protected function buildConciseVoiceSnapshot(array $audit): array
    {
        $ops = $audit['ops_tracker'] ?? [];
        $leads = $audit['chat_leads'] ?? [];
        $content = $audit['content_and_offers'] ?? [];
        $pipe = $audit['branch_and_kpi_pipeline'] ?? [];

        $rawRoster = $audit['team_roster'] ?? app(EaRosterAndKpiTelemetryService::class)->compactRosterSnapshot();
        $filteredRoster = $this->filterLegacyRosterSnapshot(is_array($rawRoster) ? $rawRoster : []);

        $nowQatar = ! empty($audit['meta']['generated_at'])
            ? Carbon::parse((string) $audit['meta']['generated_at'], OpsAuditService::TIMEZONE)
            : Carbon::now(OpsAuditService::TIMEZONE);
        $opHours = $audit['meta']['operating_hours'] ?? OpsAuditService::operatingHoursContext($nowQatar);
        $leadQueue = app(EaAutonomousFollowUpService::class)->inspectChatTeamLeadQueue($nowQatar);
        $liveModulesDigest = app(EaLiveCrmReadService::class)->buildCompactOperationalDigest($nowQatar);
        $editorScorecard = app(SocialMediaKpiScoreService::class)->buildEditorScorecard($nowQatar->format('Y-m'));
        $salonP = (array) ($editorScorecard['pillars'][ContentCalendarBrand::SALON] ?? []);
        $ritualsP = (array) ($editorScorecard['pillars'][ContentCalendarBrand::RITUALS] ?? []);
        $executiveMemories = app(EaExecutiveMemoryService::class)->compactSnapshotList(
            EaExecutiveMemoryService::DEFAULT_INJECTION_LIMIT,
            $nowQatar
        );

        return [
            'meta' => $audit['meta'] ?? [],
            'operating_hours' => $opHours,
            'salon_floor_pos_checkouts_enabled' => CrmOperationalBible::isSalonFloorPosCheckoutsEnabled(),
            'team_roster' => $filteredRoster,
            'executive_memories' => $executiveMemories,
            'owner_editor_scorecard' => [
                'owner' => 'Afnan',
                'role' => 'Owner & Social Media Editor (Dual-Brand 50/50)',
                'month' => (string) ($editorScorecard['month_key'] ?? $nowQatar->format('Y-m')),
                'overall_score' => (float) ($editorScorecard['overall_score'] ?? 0.0),
                'grade_band' => (string) data_get($editorScorecard, 'band.label', 'Underperforming'),
                'grade_sublabel' => (string) data_get($editorScorecard, 'band.sublabel', ''),
                'laleen_beauty_salon' => [
                    'weight_pct' => SocialMediaKpiScoreService::EDITOR_WEIGHT_SALON,
                    'scored' => (bool) ($salonP['scored'] ?? false),
                    'execution_pct' => $salonP['pct'] ?? null,
                    'points' => $salonP['points'] ?? null,
                    'on_time_pct' => (float) ($salonP['on_time_pct'] ?? 0.0),
                    'reels_done' => (int) ($salonP['videos_completed'] ?? 0),
                    'reels_due' => (int) ($salonP['videos_due'] ?? 0),
                    'stories_done' => (int) ($salonP['stories_completed'] ?? 0),
                    'stories_due' => (int) ($salonP['stories_due'] ?? 0),
                    'overdue_total' => (int) ($salonP['overdue_total'] ?? 0),
                    'passing' => (bool) ($salonP['passing'] ?? false),
                ],
                'laleen_rituals' => [
                    'weight_pct' => SocialMediaKpiScoreService::EDITOR_WEIGHT_RITUALS,
                    'scored' => (bool) ($ritualsP['scored'] ?? false),
                    'execution_pct' => $ritualsP['pct'] ?? null,
                    'points' => $ritualsP['points'] ?? null,
                    'on_time_pct' => (float) ($ritualsP['on_time_pct'] ?? 0.0),
                    'reels_done' => (int) ($ritualsP['videos_completed'] ?? 0),
                    'reels_due' => (int) ($ritualsP['videos_due'] ?? 0),
                    'stories_done' => (int) ($ritualsP['stories_completed'] ?? 0),
                    'stories_due' => (int) ($ritualsP['stories_due'] ?? 0),
                    'overdue_total' => (int) ($ritualsP['overdue_total'] ?? 0),
                    'passing' => (bool) ($ritualsP['passing'] ?? false),
                ],
            ],
            'ea_management_inbox' => [
                'open_count' => $ops['open_count'] ?? 0,
                'overdue_count' => $ops['overdue_count'] ?? 0,
                'escalated_count' => $ops['escalated_count'] ?? 0,
                'top_overdue' => array_slice($ops['overdue_items'] ?? [], 0, 5),
            ],
            'chat_leads' => [
                'crm_overdue' => (int) ($leadQueue['crm_overdue'] ?? 0),
                'crm_due_today' => (int) ($leadQueue['crm_due_today'] ?? 0),
                'unassigned_today' => (int) ($leadQueue['unassigned_today'] ?? 0),
                'crm_unassigned' => (int) ($leadQueue['crm_unassigned'] ?? 0),
                'recent_meta_ads_uncontacted' => (int) ($leadQueue['recent_meta_ads_uncontacted'] ?? 0),
                'meta_ads_window_hours' => EaAutonomousFollowUpService::META_ADS_RECENT_WINDOW_HOURS,
                'breakdown_text' => (string) ($leadQueue['breakdown_text'] ?? ''),
                'due_today_count' => (int) ($leadQueue['crm_due_today'] ?? 0),
                'overdue_count' => (int) ($leadQueue['crm_overdue'] ?? 0),
                'unassigned_open_leads_count' => (int) ($leadQueue['crm_unassigned'] ?? 0),
                'booked_today_count' => $leads['booked_today_count'] ?? 0,
                'unscheduled_bookings_count' => $leads['unscheduled_bookings_count'] ?? 0,
                'by_agent' => $leads['by_agent'] ?? [],
            ],
            'operational_modules' => $liveModulesDigest,
            'content_and_offers' => [
                'content_execution' => $content['content_execution'] ?? [],
                'total_overdue_content_items' => $content['total_overdue_content_items'] ?? 0,
                'red_offers_count' => count($content['red_offers'] ?? []),
                'red_offers' => array_slice($content['red_offers'] ?? [], 0, 4),
                'amber_offers_count' => count($content['amber_offers'] ?? []),
                'paid_ads_alignment_flags' => array_slice($content['paid_ads_alignment_flags'] ?? [], 0, 4),
            ],
            'branches_and_ads' => [
                'today_bookings' => $pipe['today_bookings'] ?? [],
                'yesterday_bookings' => $pipe['yesterday_bookings'] ?? [],
                'yesterday_blind_eod' => $pipe['yesterday_blind_eod'] ?? [],
                'ad_attribution_today' => $pipe['ad_attribution_today'] ?? ($liveModulesDigest['ad_leads_today'] ?? []),
                'ad_attribution_14d' => $pipe['ad_attribution_14d'] ?? [],
            ],
        ];
    }

    /**
     * Exclude retired/legacy staff names (`Arbab`, `Sana`, `Sundus`, `Faye`) from active voice roster summaries.
     *
     * @param  array<string, mixed>  $roster
     * @return array<string, mixed>
     */
    protected function filterLegacyRosterSnapshot(array $roster): array
    {
        if (isset($roster['active_team']) && is_array($roster['active_team'])) {
            $roster['active_team'] = array_values(array_filter(
                $roster['active_team'],
                fn (mixed $member): bool => is_array($member) && ! $this->isLegacyRetiredName((string) ($member['name'] ?? ''))
            ));
        }

        if (isset($roster['branch_managers']) && is_array($roster['branch_managers'])) {
            if ($this->isLegacyRetiredName((string) ($roster['branch_managers']['old_airport'] ?? ''))) {
                $roster['branch_managers']['old_airport'] = 'Ahana';
            }
            if ($this->isLegacyRetiredName((string) ($roster['branch_managers']['al_wakrah'] ?? ''))) {
                $roster['branch_managers']['al_wakrah'] = 'Rhea';
            }
        }

        return $roster;
    }

    protected function isLegacyRetiredName(string $name): bool
    {
        $clean = strtolower(trim($name));
        if ($clean === '') {
            return false;
        }

        foreach (self::LEGACY_RETIRED_NAMES as $legacy) {
            if (preg_match('/\b' . preg_quote($legacy, '/') . '\b/i', $clean) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compute live open, overdue, and MTD resolved EA Management Inbox thread counts for a team member.
     *
     * @param  \Illuminate\Support\Collection<int, EaManagementThread>  $allThreads
     * @return array{open: int, overdue: int, resolved_mtd: int, open_titles: list<string>}
     */
    protected function computeEaInboxCountsForName($allThreads, string $memberName, Carbon $nowQatar, Carbon $monthStart): array
    {
        $fullLower = strtolower(trim($memberName));
        $firstWord = explode(' ', $fullLower)[0] ?? '';
        $tokens = array_values(array_unique(array_filter([
            $fullLower,
            strlen($firstWord) >= 3 ? $firstWord : null,
        ])));

        if (empty($tokens)) {
            return ['open' => 0, 'overdue' => 0, 'resolved_mtd' => 0, 'open_titles' => []];
        }

        $open = 0;
        $overdue = 0;
        $resolvedMtd = 0;
        $openTitles = [];

        foreach ($allThreads as $thread) {
            $ownerLower = strtolower(trim((string) ($thread->staffUser?->name ?? '')));
            if ($ownerLower === '') {
                continue;
            }

            $matched = false;
            foreach ($tokens as $tok) {
                if (preg_match('/\b' . preg_quote($tok, '/') . '\b/i', $ownerLower) === 1) {
                    $matched = true;
                    break;
                }
            }
            if (! $matched) {
                continue;
            }

            if ($thread->status !== EaManagementThread::STATUS_RESOLVED) {
                $open++;
                $isOverdue = $thread->status === EaManagementThread::STATUS_ESCALATED
                    || ($thread->due_at !== null && $thread->due_at->copy()->timezone(OpsAuditService::TIMEZONE)->lte($nowQatar));
                if ($isOverdue) {
                    $overdue++;
                }
                if (count($openTitles) < 5) {
                    $openTitles[] = ($isOverdue ? '[OVERDUE] ' : '') . (string) $thread->title;
                }
            } else {
                $closedAt = $thread->updated_at;
                if ($closedAt && $closedAt->copy()->timezone(OpsAuditService::TIMEZONE)->gte($monthStart)) {
                    $resolvedMtd++;
                }
            }
        }

        return [
            'open' => $open,
            'overdue' => $overdue,
            'resolved_mtd' => $resolvedMtd,
            'open_titles' => $openTitles,
        ];
    }

    /**
     * Extract compact KPI fields from a StaffKpiScorecardService section while removing raw heavy lists.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    protected function compactScorecardEntry(array $entry): array
    {
        $keep = [];
        foreach ($entry as $k => $v) {
            if (is_scalar($v) || $v === null) {
                $keep[$k] = $v;
            } elseif (is_array($v) && count($v) <= 8) {
                $allScalar = true;
                foreach ($v as $sub) {
                    if (! is_scalar($sub) && $sub !== null) {
                        $allScalar = false;
                        break;
                    }
                }
                if ($allScalar) {
                    $keep[$k] = $v;
                }
            }
        }

        return $this->scrubSensitiveData($keep);
    }

    /**
     * Recursively strip any sensitive salary, wage, compensation, or PIN keys.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function scrubSensitiveData(array $payload): array
    {
        $clean = [];
        foreach ($payload as $key => $value) {
            if (is_string($key) && in_array(strtolower(trim($key)), self::SENSITIVE_KEYS, true)) {
                continue;
            }
            $clean[$key] = is_array($value) ? $this->scrubSensitiveData($value) : $value;
        }

        return $clean;
    }
}
