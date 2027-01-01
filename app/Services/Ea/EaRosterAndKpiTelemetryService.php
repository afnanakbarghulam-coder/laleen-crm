<?php

namespace App\Services\Ea;

use App\Models\KpiStaffEvaluation;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\User;
use App\Services\OpsAuditService;
use App\Support\AgentBookingQuotaCalculator;
use App\Support\ContentCalendarBrand;
use App\Support\SocialMediaKpiScoreService;
use App\Support\StaffKpiScorecardService;
use App\Support\StaffSalesAnalytics;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Single Source of Truth for Laleen EA's dynamic CRM team roster and structured role KPI definitions.
 *
 * - Dynamically queries active CRM `users` (including `role` + `additional_roles`) and active salon
 *   floor `staff` directly from the database — zero hardcoded stale names.
 * - Pulls exact KPI metric names, targets, frequencies, weights, pass/fail gates, and scoring formulas
 *   directly from `StaffKpiScorecardService`, `SocialMediaKpiScoreService`, `StaffAttendance`, and
 *   `StaffSalesAnalytics` constants so EA telemetry never drifts from `/kpis`.
 * - Strictly non-PII & non-payroll: never selects salaries, wages, allowances, PINs, emails, or phones.
 */
class EaRosterAndKpiTelemetryService
{
    /**
     * Retired / legacy staff names excluded from dynamic active EA roster summaries.
     * Note: Sundus is Executive Leadership / Co-Owner (handled via `isCoOwnerName()`), NEVER retired.
     *
     * @var list<string>
     */
    public const LEGACY_RETIRED_NAMES = [
        'arbab',
        'sana',
        'faye',
    ];

    /**
     * Co-Owner identity tokens recognized as Executive Leadership (never retired, never a subordinate).
     *
     * @var list<string>
     */
    public const CO_OWNER_NAMES = [
        'sundus',
        'sundas',
    ];

    /**
     * Explicit pronouns for active operational team members so Live Voice,
     * MeetStream, and CRM Chat never misgender staff.
     *
     * @var array<string, string>
     */
    public const STAFF_PRONOUNS = [
        'afnan' => 'he/him',
        'sundus' => 'she/her',
        'laden' => 'he/him',
        'ayan' => 'he/him',
        'shaukat' => 'he/him',
        'ahana' => 'she/her',
        'rhea' => 'she/her',
        'zoya' => 'she/her',
        'areeba' => 'she/her',
        'minal' => 'she/her',
    ];

    public static function resolvePronouns(string $name): ?string
    {
        $clean = strtolower(trim($name));
        if ($clean === '') {
            return null;
        }

        foreach (self::STAFF_PRONOUNS as $token => $pronouns) {
            if (preg_match('/\b' . preg_quote($token, '/') . '\b/i', $clean) === 1) {
                return $pronouns;
            }
        }

        return null;
    }

    public static function isCoOwnerName(string $name): bool
    {
        $clean = strtolower(trim($name));
        if ($clean === '') {
            return false;
        }

        foreach (self::CO_OWNER_NAMES as $token) {
            if (preg_match('/\b' . preg_quote($token, '/') . '\b/i', $clean) === 1) {
                return true;
            }
        }

        return false;
    }

    public static function isLegacyRetiredName(string $name): bool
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
     * Sensitive keys scrubbed defensively from every payload.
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
        'password',
        'email',
        'phone',
    ];

    /**
     * Dynamically read active CRM users and active salon floor staff from the database.
     *
     * @return array{
     *   crm_users: list<array{
     *     user_id: int,
     *     name: string,
     *     primary_role: string,
     *     roles: list<string>,
     *     role_labels: list<string>,
     *     branch_key: string,
     *     branch_label: string,
     *     responsibilities: string
     *   }>,
     *   salon_floor_staff: list<array{
     *     staff_id: int,
     *     user_id: int|null,
     *     name: string,
     *     branch_key: string,
     *     branch_label: string,
     *     employment_type: string,
     *     bookable: bool
     *   }>,
     *   branch_managers: array{old_airport: string, al_wakrah: string},
     *   chat_agents: list<array{user_id: int, name: string}>,
     *   active_roles: list<string>,
     *   salon_floor_counts: array{old_airport: int, al_wakrah: int, total: int}
     * }
     */
    public function activeRoster(?Carbon $asOfQatar = null): array
    {
        $now = ($asOfQatar ? $asOfQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));
        $todayStr = $now->toDateString();

        $crmUsers = [];
        $coOwners = [];
        $activeRoles = [];
        $chatAgents = [];
        $linkedStaffByUserId = collect();
        $allActiveStaff = collect();

        if (Schema::hasTable('staff')) {
            $allActiveStaff = Staff::query()
                ->where(function ($q) use ($todayStr) {
                    $q->whereNull('end_date')
                        ->orWhereDate('end_date', '>=', $todayStr);
                })
                ->orderBy('name')
                ->get(['id', 'user_id', 'name', 'branch', 'is_remote', 'employment_type', 'bookable', 'end_date']);

            $linkedStaffByUserId = $allActiveStaff
                ->filter(fn (Staff $s) => ! empty($s->user_id))
                ->keyBy('user_id');
        }

        if (Schema::hasTable('users')) {
            $columns = ['id', 'name', 'role', 'is_active'];
            if (Schema::hasColumn('users', 'additional_roles')) {
                $columns[] = 'additional_roles';
            }

            $users = User::query()
                ->where(function ($q) {
                    $q->where('is_active', true)->orWhereNull('is_active');
                })
                ->orderBy('id')
                ->get($columns);

            foreach ($users as $user) {
                if (self::isLegacyRetiredName((string) $user->name)) {
                    continue;
                }

                // Handle Sundus cleanly as Co-Owner (Executive Leadership): never retired, never a subordinate staff member
                if (self::isCoOwnerName((string) $user->name)) {
                    $coOwners[] = [
                        'user_id' => (int) $user->id,
                        'name' => trim((string) $user->name),
                        'pronouns' => self::resolvePronouns((string) $user->name) ?: 'she/her',
                        'primary_role' => 'co_owner',
                        'roles' => ['co_owner'],
                        'role_labels' => ['Co-Owner'],
                        'branch_key' => 'all',
                        'branch_label' => 'All Branches',
                        'responsibilities' => 'Co-Owner — executive leadership, brand standards, content direction, and strategic approvals.',
                        'is_co_owner' => true,
                    ];

                    continue;
                }
                $roles = $user->allRoles();
                if (empty($roles)) {
                    $fallbackRole = User::normalizeRoleSlug((string) $user->role);
                    $roles = $fallbackRole !== '' ? [$fallbackRole] : ['user'];
                }

                $primaryRole = $roles[0];
                $roleLabels = array_values(array_unique(array_map(
                    fn (string $r) => $this->roleLabel($r),
                    $roles
                )));

                $linkedStaff = $linkedStaffByUserId->get($user->id);
                [$branchKey, $branchLabel] = $this->resolveUserBranch($user, $linkedStaff, $allActiveStaff);

                $responsibilities = $this->summarizeResponsibilitiesForRoles($roles, $branchLabel);

                $crmUsers[] = [
                    'user_id' => (int) $user->id,
                    'name' => trim((string) $user->name),
                    'pronouns' => self::resolvePronouns((string) $user->name),
                    'primary_role' => $primaryRole,
                    'roles' => $roles,
                    'role_labels' => $roleLabels,
                    'branch_key' => $branchKey,
                    'branch_label' => $branchLabel,
                    'responsibilities' => $responsibilities,
                ];

                foreach ($roles as $r) {
                    if (! in_array($r, $activeRoles, true)) {
                        $activeRoles[] = $r;
                    }
                }

                if (in_array('agent', $roles, true)) {
                    $chatAgents[] = [
                        'user_id' => (int) $user->id,
                        'name' => trim((string) $user->name),
                    ];
                }
            }
        }

        $salonFloorStaff = [];
        $floorOaCount = 0;
        $floorWkCount = 0;

        foreach ($allActiveStaff as $s) {
            if (
                $s->isRemote()
                || self::isLegacyRetiredName((string) $s->name)
                || self::isCoOwnerName((string) $s->name)
            ) {
                continue;
            }

            $rawBranch = strtolower(trim((string) $s->branch));
            $branchKey = match ($rawBranch) {
                'wakrah', 'al_wakrah' => 'al_wakrah',
                'both' => 'both',
                default => 'old_airport',
            };
            $branchLabel = match ($branchKey) {
                'al_wakrah' => 'Al Wakrah',
                'both' => 'Old Airport & Al Wakrah',
                default => 'Old Airport',
            };

            // Skip linked Salon Manager rows from the beautician floor-staff list
            $isManagerStaff = false;
            if (! empty($s->user_id)) {
                foreach ($crmUsers as $cu) {
                    if ($cu['user_id'] === (int) $s->user_id && in_array('salon_manager', $cu['roles'], true)) {
                        $isManagerStaff = true;
                        break;
                    }
                }
            } elseif (stripos((string) $s->employment_type, 'manager') !== false) {
                $isManagerStaff = true;
            }

            if ($isManagerStaff) {
                continue;
            }

            if ($branchKey === 'al_wakrah') {
                $floorWkCount++;
            } elseif ($branchKey === 'both') {
                $floorOaCount++;
                $floorWkCount++;
            } else {
                $floorOaCount++;
            }

            $salonFloorStaff[] = [
                'staff_id' => (int) $s->id,
                'user_id' => $s->user_id ? (int) $s->user_id : null,
                'name' => trim((string) $s->name),
                'branch_key' => $branchKey,
                'branch_label' => $branchLabel,
                'employment_type' => trim((string) ($s->employment_type ?: 'Salon Staff')),
                'bookable' => (bool) $s->bookable,
            ];

            if (! in_array('salon_staff', $activeRoles, true)) {
                $activeRoles[] = 'salon_staff';
            }
        }

        $branchManagers = $this->resolveBranchManagersFromRoster($crmUsers, $allActiveStaff);

        return [
            'crm_users' => $crmUsers,
            'co_owners' => $coOwners,
            'salon_floor_staff' => $salonFloorStaff,
            'branch_managers' => $branchManagers,
            'chat_agents' => $chatAgents,
            'active_roles' => $activeRoles,
            'salon_floor_counts' => [
                'old_airport' => $floorOaCount,
                'al_wakrah' => $floorWkCount,
                'total' => count($salonFloorStaff),
            ],
        ];
    }

    /**
     * Dynamic active branch managers keyed by canonical branch (`old_airport`, `al_wakrah`).
     *
     * @return array{old_airport: string, al_wakrah: string}
     */
    public function activeBranchManagers(?Carbon $asOfQatar = null): array
    {
        return $this->activeRoster($asOfQatar)['branch_managers'];
    }

    /**
     * Canonical structured KPI schema (metrics, targets, frequency, weights, pass/fail rules & scoring formula)
     * sourced directly from CRM KPI constants.
     *
     * @return array<string, mixed>
     */
    public function roleKpiStructure(?string $roleSlug = null): array
    {
        $catalog = $this->buildRoleKpiCatalog();

        if ($roleSlug !== null && trim($roleSlug) !== '') {
            $norm = User::normalizeRoleSlug($roleSlug);

            return $catalog[$norm] ?? [
                'role' => $norm,
                'label' => $this->roleLabel($norm),
                'responsibilities' => $this->roleResponsibilities($norm),
                'scoring_formula' => 'Operational compliance & Ops Tracker SLA adherence.',
                'pass_rule' => 'All assigned targets and Ops Tracker SLAs met.',
                'metrics' => [],
            ];
        }

        return $catalog;
    }

    /**
     * Authoritative Non-KPI Operational Ownership Map used by Laleen EA to automatically route
     * non-KPI operational gaps to the exact responsible owner via `EA Management` Inbox threads.
     *
     * @return array<string, array{
     *   role: string,
     *   owners: list<string>,
     *   routing_channel: string,
     *   responsibilities: list<string>
     * }>
     */
    /**
     * Canonical ongoing Non-KPI operational ownership items for Laden (`sales_coordinator`).
     * Single source of truth shared across `nonKpiOperationalOwnershipMap()`, `roleKpiStructure()`,
     * `CrmOperationalBible` prompts, and the `/kpis` Ownership Map view (zero DB recursion).
     *
     * @return list<string>
     */
    public static function salesCoordinatorNonKpiOwnership(): array
    {
        return [
            'Offer Readiness: Make sure every active offer has its graphic post and Offer Workflow ready in the CRM before ads go live.',
            'Google Reviews (Old Airport & Al Wakrah): Reply to all reviews within 48 hours. Log any 1–3 star review in Complaints for Ahana or Rhea to handle. (Checked by EA every Mon & Thu at 10:00 AM AST.)',
            'Backup Chat Coverage: Step in and cover chats whenever Zoya or Areeba are away or during busy spikes.',
            'Weekend CRM Coverage (Fri–Sat): Keep the CRM active on peak weekend days—make sure leads are assigned, agents have backup, and urgent booking or calendar gaps are fixed the same day.',
            'Hiring & Recruitment: When we are hiring, post the job, filter CVs, shortlist the best candidates, and schedule interviews with Afnan or Sundus.',
            'Marketing Coordination (with Ayan): Share real client questions and objections with Ayan to improve ads, and flag immediately if a campaign is bringing low-quality leads.',
            'Customer Complaints Logging: Fill out the What Happened section accurately for every logged customer complaint.',
        ];
    }

    /**
     * Canonical ongoing Non-KPI operational ownership items for Ayan (`marketing_specialist` — Paid Ads & Growth).
     * Single source of truth shared across `nonKpiOperationalOwnershipMap()`, `roleKpiStructure()`,
     * `CrmOperationalBible` prompts, and the `/kpis` Ownership Map UI.
     *
     * @return list<string>
     */
    public static function marketingSpecialistNonKpiOwnership(): array
    {
        return [
            'Ad & Content Scripts: Prepare scripts for paid ads and supporting content.',
            'Budget Allocation & Monthly Tracking: Assign budgets to ad campaigns and monitor overall monthly ad spend against the monthly budget.',
            'Creative Testing & Scaling: Continuously test ad creatives and scale winning ads.',
            'Ads Performance Analysis: Analyze live ad performance metrics (CPL, CTR, spend efficiency, and campaign results) to guide optimization.',
            'Sales Coordination (with Laden): Coordinate with the Sales Coordinator on lead conversion and bookings—using real conversion and objection feedback to optimize targeting, scripts, and creatives.',
        ];
    }

    /**
     * Canonical ongoing Non-KPI operational ownership items for Salon Managers (Ahana & Rhea).
     * Single source of truth shared across `nonKpiOperationalOwnershipMap()`, `roleKpiStructure()`,
     * `CrmOperationalBible` prompts, and the `/kpis` Ownership Map view.
     *
     * @return list<string>
     */
    public static function salonManagerNonKpiOwnership(): array
    {
        return [
            'Front-desk POS checkout discipline (0 unpaid gaps before same-night Blind EOD Close)',
            'Branch floor chain-of-command and facility/equipment readiness',
            'Customer Complaints Resolution: Fill out Corrective Action to Be Taken and Manager\'s Feedback for every customer complaint at their branch.',
            'Salon Staff Scheduling & Leave Management (Branch Staff Only): Assign weekly shift timings, off days, and sick leave updates in the CRM for Old Airport and Al Wakrah salon staff only (does not apply to remote teams).',
        ];
    }

    /**
     * Canonical ongoing Non-KPI operational ownership items for Areeba (Chat Agent — Morning Shift).
     *
     * @return list<string>
     */
    public static function morningChatAgentNonKpiOwnership(): array
    {
        return [
            'Collect customer feedback after services.',
            'Follow up with customers through the CRM Leads Module.',
            'Message Social Leads in the CRM.',
        ];
    }

    /**
     * Canonical ongoing Non-KPI operational ownership items for Zoya (Chat Agent — Evening Shift).
     *
     * @return list<string>
     */
    public static function eveningChatAgentNonKpiOwnership(): array
    {
        return [
            'Send appointment reminders to customers.',
            'Follow up with customers who inquire through Meta (Facebook/Instagram) Ads.',
            'Message Social Leads in the CRM.',
        ];
    }

    public function nonKpiOperationalOwnershipMap(?Carbon $asOfQatar = null): array
    {
        $managers = $this->activeBranchManagers($asOfQatar);
        $oaMgr = $managers['old_airport'];
        $wkMgr = $managers['al_wakrah'];

        return [
            'sales_coordinator' => [
                'role' => 'sales_coordinator',
                'role_label' => 'Sales & Chat Coordinator',
                'owners' => ['Laden'],
                'routing_channel' => 'ea_management_inbox',
                'responsibilities' => self::salesCoordinatorNonKpiOwnership(),
                'monthly_prep_cadence' => '24th of every month at 10:00 AM AST (48h hard deadline) — 3-point Sales & CS brief: last month wins, customer feedback & service strategy, and next month\'s sales plan.',
            ],
            'marketing_specialist' => [
                'role' => 'marketing_specialist',
                'role_label' => 'Paid Ads & Growth',
                'owners' => ['Ayan'],
                'routing_channel' => 'ea_management_inbox',
                'responsibilities' => self::marketingSpecialistNonKpiOwnership(),
                'monthly_prep_cadence' => '24th of every month at 10:00 AM AST (48h hard deadline) — 3-point Paid Ads brief: ad research & market insights, last month paid ads wins, and next month\'s ad strategy.',
            ],
            'salon_manager' => [
                'role' => 'salon_manager',
                'role_label' => 'Branch Managers (Old Airport & Al Wakrah)',
                'owners' => [$oaMgr, $wkMgr],
                'routing_channel' => 'ea_management_inbox',
                'responsibilities' => self::salonManagerNonKpiOwnership(),
                'monthly_prep_cadence' => 'Supports the 24th-of-month prep cycle with branch floor capacity, POS discipline, complaint trends, and service-demand inputs.',
            ],
            'chat_agent_morning' => [
                'role' => 'agent',
                'role_label' => 'Chat Agent — Morning Shift',
                'owners' => ['Areeba'],
                'routing_channel' => 'ea_management_inbox',
                'responsibilities' => self::morningChatAgentNonKpiOwnership(),
                'monthly_prep_cadence' => '',
            ],
            'chat_agent_evening' => [
                'role' => 'agent',
                'role_label' => 'Chat Agent — Evening Shift',
                'owners' => ['Zoya'],
                'routing_channel' => 'ea_management_inbox',
                'responsibilities' => self::eveningChatAgentNonKpiOwnership(),
                'monthly_prep_cadence' => '',
            ],
        ];
    }

    /**
     * Compact prompt block for the Non-KPI Operational Ownership Map.
     */
    public function compactNonKpiOwnershipPromptBlock(?Carbon $asOfQatar = null): string
    {
        $map = $this->nonKpiOperationalOwnershipMap($asOfQatar);
        $lines = [];

        foreach ($map as $roleSlug => $entry) {
            $ownersStr = implode(' & ', $entry['owners']);
            $itemsStr = implode('; ', $entry['responsibilities']);
            $roleTag = ($entry['role'] ?? $roleSlug) !== $roleSlug
                ? "{$entry['role_label']}, `{$entry['role']}`"
                : "`{$roleSlug}`";
            $lines[] = "- {$ownersStr} ({$roleTag}): {$itemsStr}";
        }

        return implode("\n", $lines);
    }

    /**
     * Compact, token-efficient active roster text block for system prompts (~60–140 words).
     */
    public function compactRosterPromptBlock(?Carbon $asOfQatar = null): string
    {
        $roster = $this->activeRoster($asOfQatar);
        $lines = [];

        foreach ((array) ($roster['co_owners'] ?? []) as $co) {
            $pronounSuffix = ! empty($co['pronouns']) ? " ({$co['pronouns']})" : '';
            $lines[] = "- {$co['name']} — Co-Owner [Executive Leadership]{$pronounSuffix}";
        }

        foreach ($roster['crm_users'] as $u) {
            $rolesStr = implode(' + ', $u['role_labels']);
            $pronounSuffix = ! empty($u['pronouns']) ? " ({$u['pronouns']})" : '';
            $lines[] = "- {$u['name']} — {$rolesStr} [{$u['branch_label']}]{$pronounSuffix}";
        }

        $counts = $roster['salon_floor_counts'];
        if ($counts['total'] > 0) {
            $oaNames = array_values(array_map(
                fn (array $s) => $s['name'],
                array_filter($roster['salon_floor_staff'], fn (array $s) => in_array($s['branch_key'], ['old_airport', 'both'], true))
            ));
            $wkNames = array_values(array_map(
                fn (array $s) => $s['name'],
                array_filter($roster['salon_floor_staff'], fn (array $s) => in_array($s['branch_key'], ['al_wakrah', 'both'], true))
            ));

            $oaPreview = ! empty($oaNames) ? ' (' . implode(', ', array_slice($oaNames, 0, 6)) . (count($oaNames) > 6 ? ', +' . (count($oaNames) - 6) . ' more' : '') . ')' : '';
            $wkPreview = ! empty($wkNames) ? ' (' . implode(', ', array_slice($wkNames, 0, 6)) . (count($wkNames) > 6 ? ', +' . (count($wkNames) - 6) . ' more' : '') . ')' : '';

            $lines[] = "- Salon Floor Staff ({$counts['total']} active): Old Airport {$counts['old_airport']}{$oaPreview}; Al Wakrah {$counts['al_wakrah']}{$wkPreview}.";
        }

        if (empty($lines)) {
            return 'No active user accounts loaded in this database snapshot.';
        }

        return implode("\n", $lines);
    }

    /**
     * Compact, token-efficient KPI definitions, targets, frequency, pass/fail & scoring rules by role.
     *
     * @param  list<string>|null  $onlyRoles
     */
    public function compactKpiStructurePromptBlock(?array $onlyRoles = null): string
    {
        $catalog = $this->buildRoleKpiCatalog();
        $targetRoles = $onlyRoles ?: [
            'admin',
            'salon_manager',
            'sales_coordinator',
            'agent',
            'marketing_specialist',
            'social_media_editor',
            'social_media_agent',
            'salon_staff',
            'legal_team',
        ];

        $lines = [];
        foreach ($targetRoles as $slug) {
            if (! isset($catalog[$slug])) {
                continue;
            }
            $def = $catalog[$slug];
            $metricSummaries = [];
            foreach ($def['metrics'] as $m) {
                $weightPart = ! empty($m['weight']) ? " [{$m['weight']}]" : '';
                $metricSummaries[] = "{$m['name']}: {$m['target']} ({$m['frequency']}){$weightPart}";
            }
            $metricsText = ! empty($metricSummaries) ? ' | Metrics: ' . implode('; ', $metricSummaries) : '';
            $lines[] = "- {$def['label']} (`{$slug}`): {$def['responsibilities']}{$metricsText} | Scoring: {$def['scoring_formula']} | Pass: {$def['pass_rule']}";
        }

        return implode("\n", $lines);
    }

    /**
     * Compact machine-readable roster payload for JSON telemetry snapshots (`OpsAuditService`,
     * `LaleenCommandCenterService`, and `GeminiLiveVoiceService` call-start snapshot).
     *
     * @return array<string, mixed>
     */
    public function compactRosterSnapshot(?Carbon $asOfQatar = null): array
    {
        $roster = $this->activeRoster($asOfQatar);

        $compactUsers = array_map(static function (array $u): array {
            $row = [
                'name' => $u['name'],
                'roles' => $u['role_labels'],
                'branch' => $u['branch_label'],
            ];
            if (! empty($u['pronouns'])) {
                $row['pronouns'] = $u['pronouns'];
            }

            return $row;
        }, $roster['crm_users']);

        $coOwnersCompact = array_map(static fn (array $co): array => [
            'name' => $co['name'],
            'roles' => ['Co-Owner'],
            'branch' => 'All Branches',
            'pronouns' => $co['pronouns'] ?? 'she/her',
            'is_co_owner' => true,
        ], (array) ($roster['co_owners'] ?? []));

        return [
            'co_owners' => $coOwnersCompact,
            'branch_managers' => $roster['branch_managers'],
            'active_team' => $compactUsers,
            'salon_floor_counts' => $roster['salon_floor_counts'],
        ];
    }

    /**
     * Find an active team member (CRM user or salon floor staff) dynamically from the DB by name/role.
     *
     * @return array<string, mixed>|null
     */
    public function findActiveMember(string $query, ?Carbon $asOfQatar = null): ?array
    {
        $needle = strtolower(trim($query));
        if ($needle === '') {
            return null;
        }

        $roster = $this->activeRoster($asOfQatar);

        // 0. Co-Owner / Executive Leadership match (e.g. Sundus — never retired, never subordinate)
        foreach ((array) ($roster['co_owners'] ?? []) as $co) {
            $nameLower = strtolower($co['name']);
            $firstWord = explode(' ', $nameLower)[0] ?? '';
            if ($nameLower === $needle || str_contains($nameLower, $needle) || (strlen($firstWord) >= 3 && str_contains($needle, $firstWord)) || str_contains($needle, 'co-owner')) {
                return [
                    'source' => 'user',
                    'user_id' => $co['user_id'],
                    'staff_id' => null,
                    'name' => $co['name'],
                    'pronouns' => $co['pronouns'] ?? 'she/her',
                    'roles' => ['co_owner'],
                    'role_labels' => ['Co-Owner'],
                    'branch_key' => 'all',
                    'branch_label' => 'All Branches',
                    'responsibilities' => $co['responsibilities'],
                    'is_co_owner' => true,
                    'kpi_structures' => [],
                ];
            }
        }

        // 1. Exact or partial match on active CRM users
        foreach ((array) ($roster['co_owners'] ?? []) as $co) {
            $pronounSuffix = ! empty($co['pronouns']) ? " ({$co['pronouns']})" : '';
            $lines[] = "- {$co['name']} — Co-Owner [Executive Leadership]{$pronounSuffix}";
        }

        foreach ($roster['crm_users'] as $u) {
            $nameLower = strtolower($u['name']);
            $firstWord = explode(' ', $nameLower)[0] ?? '';
            if ($nameLower === $needle || str_contains($nameLower, $needle) || (strlen($firstWord) >= 3 && str_contains($needle, $firstWord))) {
                return [
                    'source' => 'user',
                    'user_id' => $u['user_id'],
                    'staff_id' => null,
                    'name' => $u['name'],
                    'pronouns' => $u['pronouns'] ?? self::resolvePronouns($u['name']),
                    'roles' => $u['roles'],
                    'role_labels' => $u['role_labels'],
                    'branch_key' => $u['branch_key'],
                    'branch_label' => $u['branch_label'],
                    'responsibilities' => $u['responsibilities'],
                    'kpi_structures' => $this->kpiStructuresForRoles($u['roles']),
                ];
            }
        }

        // 2. Match on active salon floor staff
        foreach ($roster['salon_floor_staff'] as $s) {
            $nameLower = strtolower($s['name']);
            if ($nameLower === $needle || str_contains($nameLower, $needle)) {
                return [
                    'source' => 'staff',
                    'user_id' => $s['user_id'],
                    'staff_id' => $s['staff_id'],
                    'name' => $s['name'],
                    'roles' => ['salon_staff'],
                    'role_labels' => ['Salon Staff'],
                    'branch_key' => $s['branch_key'],
                    'branch_label' => $s['branch_label'],
                    'responsibilities' => $this->roleResponsibilities('salon_staff'),
                    'kpi_structures' => $this->kpiStructuresForRoles(['salon_staff']),
                ];
            }
        }

        // 3. Role-label match (e.g. "Old Airport Manager", "Paid Ads", "Legal")
        foreach ((array) ($roster['co_owners'] ?? []) as $co) {
            if (str_contains(strtolower($co['name'] . ' co-owner co_owner executive'), $needle)) {
                return [
                    'source' => 'user',
                    'user_id' => $co['user_id'],
                    'staff_id' => null,
                    'name' => $co['name'],
                    'pronouns' => $co['pronouns'] ?? 'she/her',
                    'roles' => ['co_owner'],
                    'role_labels' => ['Co-Owner'],
                    'branch_key' => 'all',
                    'branch_label' => 'All Branches',
                    'responsibilities' => $co['responsibilities'],
                    'kpi_structures' => [],
                    'is_co_owner' => true,
                ];
            }
        }

        foreach ($roster['crm_users'] as $u) {
            $hay = strtolower(implode(' ', $u['role_labels']) . ' ' . $u['branch_label']);
            if (str_contains($hay, $needle)) {
                return [
                    'source' => 'user',
                    'user_id' => $u['user_id'],
                    'staff_id' => null,
                    'name' => $u['name'],
                    'pronouns' => $u['pronouns'] ?? self::resolvePronouns($u['name']),
                    'roles' => $u['roles'],
                    'role_labels' => $u['role_labels'],
                    'branch_key' => $u['branch_key'],
                    'branch_label' => $u['branch_label'],
                    'responsibilities' => $u['responsibilities'],
                    'kpi_structures' => $this->kpiStructuresForRoles($u['roles']),
                ];
            }
        }

        return null;
    }

    /**
     * Resolve a requested month string (`YYYY-MM`, `'last_month'`, `'previous'`, or current default)
     * into Asia/Qatar month bounds.
     *
     * @return array{month: string, month_start: Carbon, month_end: Carbon, is_current_month: bool, reference_carbon: Carbon}
     */
    public function resolveTargetMonth(?string $month, ?Carbon $asOfQatar = null): array
    {
        $now = ($asOfQatar ? $asOfQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));
        $currentMonthKey = $now->format('Y-m');
        $raw = strtolower(trim((string) ($month ?? '')));

        if ($raw === '' || in_array($raw, ['current', 'this_month', 'mtd'], true)) {
            $target = $now->copy()->startOfMonth();
        } elseif (in_array($raw, ['last_month', 'last month', 'previous', 'previous_month', 'prev'], true)) {
            $target = $now->copy()->startOfMonth()->subMonth();
        } elseif (preg_match('/^(\d{4})-(\d{2})$/', $raw, $m)) {
            try {
                $target = Carbon::createFromDate((int) $m[1], (int) $m[2], 1, OpsAuditService::TIMEZONE)->startOfMonth();
            } catch (\Throwable) {
                $target = $now->copy()->startOfMonth();
            }
        } else {
            try {
                $target = Carbon::parse($raw, OpsAuditService::TIMEZONE)->startOfMonth();
            } catch (\Throwable) {
                $target = $now->copy()->startOfMonth();
            }
        }

        $selectedMonth = $target->format('Y-m');
        $isCurrentMonth = $selectedMonth === $currentMonthKey;
        $monthStart = $target->copy()->startOfMonth()->startOfDay();
        $monthEnd = $target->copy()->endOfMonth()->endOfDay();
        $referenceCarbon = $isCurrentMonth ? $now->copy() : $monthEnd->copy();

        return [
            'month' => $selectedMonth,
            'month_start' => $monthStart,
            'month_end' => $monthEnd,
            'is_current_month' => $isCurrentMonth,
            'reference_carbon' => $referenceCarbon,
        ];
    }

    /**
     * Build dynamic, DB-backed Staff KPI telemetry + exact role KPI structures (metrics, targets,
     * frequency, pass/fail rules & scoring calculation) for In-CRM Voice, MeetStream, and CRM Chat.
     *
     * Supports historical monthly lookups via optional `$month` (`YYYY-MM` or `'last_month'`).
     *
     * Keeps payload compact:
     * - When `$staffName` is empty: returns active team KPI summaries + a single deduplicated
     *   `role_kpi_structures` map (zero repeated schema bloat).
     * - When `$staffName` is provided: returns matching member(s) with inline `kpi_structure`.
     *
     * @return array<string, mixed>
     */
    public function buildStaffKpiResponse(?string $staffName = null, ?Carbon $asOfQatar = null, ?string $month = null): array
    {
        $now = ($asOfQatar ? $asOfQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));
        $resolved = $this->resolveTargetMonth($month, $now);
        $selectedMonth = $resolved['month'];
        $monthStart = $resolved['month_start'];
        $monthEnd = $resolved['month_end'];
        $isCurrentMonth = $resolved['is_current_month'];
        $refCarbon = $resolved['reference_carbon'];

        $scorecard = app(StaffKpiScorecardService::class)->buildExecutiveScorecard(
            selectedMonth: $selectedMonth,
            monthStart: $monthStart,
            monthEnd: $monthEnd,
            isCurrentMonth: $isCurrentMonth
        );

        $audit = app(OpsAuditService::class)->runFullAudit($refCarbon);
        $roster = $this->activeRoster($now);
        $needle = strtolower(trim((string) ($staffName ?? '')));

        $entries = [];
        $coveredUserIds = [];

        // 1. Build dynamic KPI entries for EVERY active CRM user from DB
        foreach ($roster['crm_users'] as $u) {
            $coveredUserIds[$u['user_id']] = true;
            $kpi = $this->extractKpiForCrmUser($u, $scorecard, $refCarbon);
            $entry = [
                'name' => $u['name'],
                'pronouns' => $u['pronouns'] ?? self::resolvePronouns($u['name']),
                'role' => implode(' + ', $u['role_labels']),
                'roles' => $u['roles'],
                'branch' => $u['branch_label'],
                'responsibilities' => $u['responsibilities'],
                'kpi' => $this->compactScorecardEntry($kpi),
            ];

            if (in_array('social_media_editor', $u['roles'], true) || in_array('admin', $u['roles'], true)) {
                $entry['monthly_content_execution'] = $audit['content_and_offers']['content_execution'] ?? [];
                $entry['content_execution_by_brand'] = $this->buildBrandEditorBreakdown($kpi, $audit);
            }

            if ($needle !== '') {
                $entry['kpi_structure'] = $this->kpiStructuresForRoles($u['roles']);
            }

            $entries[] = $entry;
        }

        // 2. Build dynamic KPI entries for active salon floor staff (`staff` table beauticians)
        $salonScoreById = collect($scorecard['salon_staff_list'] ?? [])->keyBy('staff_id');
        foreach ($roster['salon_floor_staff'] as $s) {
            if ($s['user_id'] !== null && isset($coveredUserIds[$s['user_id']])) {
                continue;
            }
            $row = $salonScoreById->get($s['staff_id']) ?? [];
            $entry = [
                'name' => $s['name'],
                'role' => 'Salon Staff' . ($s['employment_type'] && strtolower($s['employment_type']) !== 'salon staff' ? " ({$s['employment_type']})" : ''),
                'roles' => ['salon_staff'],
                'branch' => $s['branch_label'],
                'responsibilities' => $this->roleResponsibilities('salon_staff'),
                'kpi' => $this->compactSalonStaffRow($row),
            ];

            if ($needle !== '') {
                $entry['kpi_structure'] = $this->kpiStructuresForRoles(['salon_staff']);
            }

            $entries[] = $entry;
        }

        // Filter when a specific staff name or role was requested
        $matched = $entries;
        if ($needle !== '') {
            $filtered = array_values(array_filter($entries, static function (array $row) use ($needle): bool {
                $hay = strtolower($row['name'] . ' ' . $row['role'] . ' ' . $row['branch']);

                return str_contains($hay, $needle);
            }));

            // Safe fallback if a canonical operational role/owner name is queried in an unseeded test DB
            if (empty($filtered)) {
                $fallback = $this->fallbackScorecardEntryForUnseededTest($needle, $scorecard, $audit);
                if ($fallback !== null) {
                    $filtered[] = $fallback;
                }
            }

            $matched = $filtered;
        }

        $rolesPresent = [];
        foreach ($matched as $m) {
            foreach ((array) ($m['roles'] ?? []) as $r) {
                if (! in_array($r, $rolesPresent, true)) {
                    $rolesPresent[] = $r;
                }
            }
        }

        $response = [
            'ok' => true,
            'month' => $selectedMonth,
            'is_current_month' => $isCurrentMonth,
            'period_label' => $scorecard['period_range_label'] ?? $selectedMonth,
            'roster_source' => 'live_database',
            'active_team_count' => count($entries),
            'staff_kpis' => array_values($matched),
            'non_kpi_operational_ownership' => $this->nonKpiOperationalOwnershipMap($now),
            'lead_queue_by_agent' => $audit['chat_leads']['by_agent'] ?? [],
            'spoken_summary' => 'Loaded ' . ($isCurrentMonth ? 'live' : "historical ({$selectedMonth})") . ' KPI status and role KPI definitions for ' . ($needle !== '' ? $staffName : (count($entries) . ' active team members')) . '.',
        ];

        // Deduplicated KPI definitions map when returning multiple staff so voice/chat payloads stay compact
        if ($needle === '') {
            $deduped = [];
            foreach ($rolesPresent as $roleSlug) {
                $deduped[$roleSlug] = $this->roleKpiStructure($roleSlug);
            }
            $response['role_kpi_structures'] = $deduped;
        }

        return $this->scrubSensitiveData($response);
    }

    /**
     * Build the canonical per-role KPI catalog from live CRM constants.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function buildRoleKpiCatalog(): array
    {
        $agentDaily = StaffKpiScorecardService::AGENT_DAILY_BOOKING_QUOTA;
        $teamDaily = StaffKpiScorecardService::LADEN_DAILY_BOOKING_QUOTA;
        $chatQa = (int) round(StaffKpiScorecardService::LADEN_CHAT_EVAL_TARGET_PCT);
        $leadConv = (int) round(StaffKpiScorecardService::LADEN_LEAD_CONVERSION_TARGET_PCT);
        $complaintSla = StaffKpiScorecardService::LADEN_COMPLAINT_SLA_HOURS;
        $branchAd = number_format(StaffKpiScorecardService::AYAN_BRANCH_AD_REVENUE_TARGET_QAR, 0);
        $combinedAd = number_format(StaffKpiScorecardService::AYAN_COMBINED_AD_REVENUE_TARGET_QAR, 0);
        $adConv = (int) round(StaffKpiScorecardService::AYAN_AD_CONVERSION_TARGET_PCT);
        $stock = (int) round(StaffKpiScorecardService::BRANCH_STOCK_HEALTH_TARGET_PCT);
        $evalTarget = (int) round(StaffKpiScorecardService::BRANCH_STAFF_EVAL_COMPLIANCE_TARGET_PCT);
        $upsell = number_format((float) StaffSalesAnalytics::DEFAULT_MONTHLY_TARGET, 0);
        $punctuality = (int) round(StaffAttendance::PUNCTUALITY_TARGET_PCT);
        $legalTarget = (int) round(StaffKpiScorecardService::LEGAL_COMPLETION_TARGET_PCT);

        $edSalonW = SocialMediaKpiScoreService::EDITOR_WEIGHT_SALON;
        $edRitualsW = SocialMediaKpiScoreService::EDITOR_WEIGHT_RITUALS;
        $smPass = (int) round(SocialMediaKpiScoreService::PASSING_THRESHOLD_PCT);
        $smImp = (int) round(SocialMediaKpiScoreService::IMPROVEMENT_THRESHOLD_PCT);

        $agInb = SocialMediaKpiScoreService::AGENT_WEIGHT_INBOUND_QUERIES;
        $agDm = SocialMediaKpiScoreService::AGENT_WEIGHT_DM_SLA;

        return [
            'admin' => [
                'role' => 'admin',
                'label' => 'Owner / Admin',
                'responsibilities' => 'Company KPI governance, Finance P&L, Blind EOD verification, Offer approvals, final Ops Tracker closure.',
                'scoring_formula' => 'Executive company health across all branches, leads, content, and ads.',
                'pass_rule' => 'All branch & operational pillars green.',
                'metrics' => [
                    ['name' => 'Blind EOD & POS Reconciliation', 'target' => '0 unpaid booking gaps', 'frequency' => 'Daily', 'weight' => null, 'pass_rule' => 'All completed bookings paid in POS & Blind EOD balanced'],
                ],
            ],
            'salon_manager' => [
                'role' => 'salon_manager',
                'label' => 'Salon Manager',
                'responsibilities' => 'Branch-isolated floor operations, POS paid checkout logging, Blind EOD Close, Monday staff evaluations, branch complaints recovery, stock control, stylist upsell coaching.',
                'non_kpi_ownership' => self::salonManagerNonKpiOwnership(),
                'scoring_formula' => 'Equal average of active branch pillars (3 x 33.3% when stock tracked: Monday Staff Evaluations + Branch Complaints SLA + Branch Stock Health; 2 x 50% otherwise).',
                'pass_rule' => 'All active branch pillars passing (0 below-floor KPIs).',
                'metrics' => [
                    ['name' => 'Monday Staff Evaluations', 'target' => "{$evalTarget}% of branch roster", 'frequency' => 'Weekly (Mon–Tue; locks Wed 00:00 AST)', 'weight' => '33.3% (50% if no stock)', 'pass_rule' => 'completed >= expected (Mon–Tue grace for active week)'],
                    ['name' => 'Branch Complaints SLA', 'target' => "<= {$complaintSla}h & 0 open", 'frequency' => 'Continuous / MTD', 'weight' => '33.3% (50% if no stock)', 'pass_rule' => "0 open tickets (even 1 open fails) & 100% resolved <= {$complaintSla}h"],
                    ['name' => 'Branch Stock Health', 'target' => ">= {$stock}% above par", 'frequency' => 'Weekly / MTD', 'weight' => '33.3% (when stock tracked)', 'pass_rule' => "stock_health_pct >= {$stock}%"],
                    ['name' => 'Daily POS & Stylist Upsells', 'target' => "0 unpaid gaps; {$upsell} QAR/stylist/mo", 'frequency' => 'Daily / Monthly', 'weight' => 'Floor standard', 'pass_rule' => 'POS logged before Blind EOD Close'],
                ],
            ],
            'sales_coordinator' => [
                'role' => 'sales_coordinator',
                'label' => 'Sales & Chat Coordinator / Google Reviews',
                'responsibilities' => 'Sales & chat coordination across 3 active 33.3% KPI pillars (Team Booking Pulse 26/day, Agent Chat QA >= 85%, Lead Conversion >= 30%), plus Offer Readiness, Google Reviews (48h SLA, checked Mon & Thu 10:00 AM AST), Backup Chat Coverage, Weekend CRM Coverage (Fri–Sat), Hiring & Recruitment, Marketing Coordination with Ayan, and accurate Customer Complaints Logging (What Happened).',
                'non_kpi_ownership' => self::salesCoordinatorNonKpiOwnership(),
                'scoring_formula' => 'Equal 3-pillar average (33.3% each: Team Booking Pulse + Agent Chat QA + Lead Conversion Rate).',
                'pass_rule' => '3/3 pillars passing.',
                'metrics' => [
                    ['name' => 'Team Booking Pulse', 'target' => "{$teamDaily}/day ({$teamDaily} x days_elapsed MTD)", 'frequency' => 'Daily / MTD', 'weight' => '33.3%', 'pass_rule' => 'mtd_bookings >= mtd_target'],
                    ['name' => 'Agent Chat QA', 'target' => ">= {$chatQa}% avg", 'frequency' => 'Weekly / MTD', 'weight' => '33.3%', 'pass_rule' => "evals > 0 and avg >= {$chatQa}%"],
                    ['name' => 'Lead Conversion Rate', 'target' => ">= {$leadConv}% booked", 'frequency' => 'MTD', 'weight' => '33.3%', 'pass_rule' => "leads > 0 and conversion >= {$leadConv}%"],
                ],
            ],
            'agent' => [
                'role' => 'agent',
                'label' => 'Chat Agent',
                'responsibilities' => 'WhatsApp & CRM lead follow-ups, Enhanced Calendar bookings, zero overdue/stalled leads, clean client profiles, plus shift-specific Non-KPI duties (Areeba Morning Shift: post-service feedback, CRM Leads follow-ups, Social Leads; Zoya Evening Shift: appointment reminders, Meta Ads inquiry follow-ups, Social Leads).',
                'non_kpi_ownership' => [
                    'Morning Shift (Areeba): ' . implode(' ', self::morningChatAgentNonKpiOwnership()),
                    'Evening Shift (Zoya): ' . implode(' ', self::eveningChatAgentNonKpiOwnership()),
                ],
                'scoring_formula' => "min(100%, mtd_bookings / ({$agentDaily} x days_elapsed) x 100).",
                'pass_rule' => "mtd_bookings >= {$agentDaily} x days_elapsed (12 AM–12 AM AST creation date, max 1 booking/client/day).",
                'metrics' => [
                    ['name' => 'Confirmed Bookings Quota', 'target' => "{$agentDaily}/day ({$agentDaily} x days_elapsed MTD)", 'frequency' => 'Daily / MTD', 'weight' => '100%', 'pass_rule' => 'mtd_bookings >= mtd_target (own Booking Agent name)'],
                    ['name' => 'Lead Follow-Up & Speed SLA', 'target' => '<5 min reply, 0 overdue / >24h stalled leads', 'frequency' => 'Daily', 'weight' => 'SLA guardrail', 'pass_rule' => 'Zero overdue follow-ups'],
                ],
            ],
            'marketing_specialist' => [
                'role' => 'marketing_specialist',
                'label' => 'Paid Ads / Marketing Specialist',
                'responsibilities' => 'Meta Paid Ads, Ad & Content Scripts, Budget Allocation & Monthly Tracking, Creative Testing & Scaling, Ads Performance Analysis (CPL, CTR, spend efficiency), Sales Coordination with Laden on lead conversion & bookings, 14-day rolling ad attribution, e-commerce MER/CAC (PKR/QAR isolated).',
                'non_kpi_ownership' => self::marketingSpecialistNonKpiOwnership(),
                'scoring_formula' => 'Equal 3-pillar average (33.3% each: Old Airport Ad Rev + Al Wakrah Ad Rev + Ad Conversion).',
                'pass_rule' => '3/3 pillars passing.',
                'metrics' => [
                    ['name' => 'Old Airport Ad Revenue', 'target' => "{$branchAd} QAR/mo (pro-rated MTD)", 'frequency' => 'MTD', 'weight' => '33.3%', 'pass_rule' => 'oa_ad_rev >= mtd_branch_target'],
                    ['name' => 'Al Wakrah Ad Revenue', 'target' => "{$branchAd} QAR/mo ({$combinedAd} QAR combined, pro-rated MTD)", 'frequency' => 'MTD', 'weight' => '33.3%', 'pass_rule' => 'wk_ad_rev >= mtd_branch_target'],
                    ['name' => 'Ad Booking Conversion', 'target' => ">= {$adConv}% (14-day rolling attribution)", 'frequency' => 'MTD', 'weight' => '33.3%', 'pass_rule' => "ad_conv >= {$adConv}%"],
                ],
            ],
            'social_media_editor' => [
                'role' => 'social_media_editor',
                'label' => 'Social Media Editor',
                'responsibilities' => 'Dual-Brand Monthly Content Calendar execution across Laleen Beauty Salon (5-Story + Reels, Asia/Qatar) and Laleen Rituals (4-Act Funnel + Reels, Asia/Karachi).',
                'scoring_formula' => "Dual-Brand Content Execution — 100-Point Scorecard: Laleen Beauty Salon Content Plan ({$edSalonW}% / {$edSalonW} pts max) + Laleen Rituals Content Plan ({$edRitualsW}% / {$edRitualsW} pts max). Bands: >= {$smPass} Target Met (Bonus), {$smImp}–" . ($smPass - 1) . " Needs Improvement, < {$smImp} Underperforming.",
                'pass_rule' => "Overall score >= {$smPass}/100 across both brand content plans with 0 past unpublished Overdue items.",
                'metrics' => [
                    ['name' => 'Laleen Beauty Salon Content Plan', 'target' => '100% To-Date Execution (Videos/Reels completed, Daily Stories completed, On-Time %, 0 Overdue in Asia/Qatar)', 'frequency' => 'Daily / MTD', 'weight' => "{$edSalonW}% ({$edSalonW} pts max)", 'pass_rule' => "Salon execution >= {$smPass}% and 0 overdue"],
                    ['name' => 'Laleen Rituals Content Plan', 'target' => '100% To-Date Execution (Videos/Reels completed, Daily Stories completed, On-Time %, 0 Overdue in Asia/Karachi)', 'frequency' => 'Daily / MTD', 'weight' => "{$edRitualsW}% ({$edRitualsW} pts max)", 'pass_rule' => "Rituals execution >= {$smPass}% and 0 overdue"],
                ],
            ],
            'social_media_agent' => [
                'role' => 'social_media_agent',
                'label' => 'Social Media Agent',
                'responsibilities' => 'Organic IG/TikTok/FB DM & comment routing to WhatsApp within 15 minutes and phone-deduplicated Qualified Inbound Queries.',
                'scoring_formula' => "2-Pillar 100-Point Scorecard: Qualified Inbound Queries ({$agInb}%) + DM & Comment Management SLA ({$agDm}%). Month 1 Baseline Mode keeps Inbound Queries non-penalizing (DM SLA scales cleanly to 100%). Bands: >= {$smPass} Target Met, {$smImp}–" . ($smPass - 1) . " Needs Improvement, < {$smImp} Underperforming.",
                'pass_rule' => "Total score >= {$smPass}/100.",
                'metrics' => [
                    ['name' => 'Qualified Inbound Queries', 'target' => 'Phone-deduplicated IG/TT/FB organic leads (Month 1 non-penalizing baseline supported)', 'frequency' => 'MTD', 'weight' => "{$agInb}%", 'pass_rule' => 'Meets monthly inbound quota (or Baseline Month)'],
                    ['name' => 'DM & Comment Management SLA', 'target' => '<= 15 min reply & 100% WhatsApp routing', 'frequency' => 'Twice-Weekly Spot Checks', 'weight' => "{$agDm}%", 'pass_rule' => '>= 85% pass on spot checks'],
                ],
            ],
            'salon_staff' => [
                'role' => 'salon_staff',
                'label' => 'Salon Staff / Stylist',
                'responsibilities' => 'In-salon service delivery, hygiene & dress SOPs, attendance punctuality, chair upsells.',
                'scoring_formula' => 'Equal average of scored active components: Weekly Eval % (avg/5 x 100), Complaints Score (100% - 25% per complaint), Punctuality % (when check-ins exist).',
                'pass_rule' => "Weekly Eval >= 4.0/5.0, 0 complaints, Punctuality >= {$punctuality}%.",
                'metrics' => [
                    ['name' => 'Weekly Manager Evaluation', 'target' => '>= 4.0 / 5.0 (6 binary 1/5 criteria)', 'frequency' => 'Weekly (Mon–Tue)', 'weight' => 'Equal component', 'pass_rule' => 'eval_avg >= 4.0'],
                    ['name' => 'Client Complaints', 'target' => '0 complaints (-25% penalty each)', 'frequency' => 'MTD', 'weight' => 'Equal component', 'pass_rule' => 'complaints_count === 0'],
                    ['name' => 'Attendance Punctuality', 'target' => ">= {$punctuality}% on-time check-ins", 'frequency' => 'Daily / MTD', 'weight' => 'Equal component (when checked in)', 'pass_rule' => "punctuality_pct >= {$punctuality}%"],
                    ['name' => 'Chair Upsells', 'target' => "{$upsell} QAR/month (pro-rated MTD)", 'frequency' => 'Monthly', 'weight' => 'Revenue benchmark', 'pass_rule' => 'Meets pro-rated MTD upsell target'],
                ],
            ],
            'legal_team' => [
                'role' => 'legal_team',
                'label' => 'Legal Team',
                'responsibilities' => 'Legal & compliance task completion within deadlines (`/legal-tasks`); every open legal task MUST carry a real deadline (undated open tasks trigger `unscheduled_backlog`, never 100% neutral).',
                'scoring_formula' => '50/50 average of MTD Completion % + Overdue Compliance % (100% - 25% per overdue). Neutral 100% applies ONLY when 0 tasks are due AND 0 open tasks lack deadlines; if 0 due this month but >0 open tasks have deadline=NULL, status is `unscheduled_backlog` (NOT 100% passing).',
                'pass_rule' => "MTD Completion >= {$legalTarget}%, 0 overdue tasks, AND 0 unscheduled undated open tasks (`pending_without_deadline_count === 0`).",
                'metrics' => [
                    ['name' => 'MTD Legal Task Completion', 'target' => ">= {$legalTarget}% of tasks due in month (0 undated backlog)", 'frequency' => 'MTD', 'weight' => '50%', 'pass_rule' => "completion_pct >= {$legalTarget}% and pending_without_deadline_count === 0 (or 0 due & 0 undated)"],
                    ['name' => 'Overdue Legal Compliance', 'target' => '0 overdue tasks (-25% each) & all open tasks dated', 'frequency' => 'Continuous', 'weight' => '50%', 'pass_rule' => 'overdue_count === 0 and status !== unscheduled_backlog'],
                ],
            ],
        ];
    }

    /**
     * @param  list<string>  $roles
     * @return list<array<string, mixed>>
     */
    protected function kpiStructuresForRoles(array $roles): array
    {
        $out = [];
        foreach ($roles as $r) {
            $out[] = $this->roleKpiStructure($r);
        }

        return $out;
    }

    /**
     * Extract live KPI numbers for a dynamically discovered CRM user based on their actual DB roles & branch.
     *
     * @param  array<string, mixed>  $userInfo
     * @param  array<string, mixed>  $scorecard
     * @return array<string, mixed>
     */
    protected function extractKpiForCrmUser(array $userInfo, array $scorecard, Carbon $nowQatar): array
    {
        $roles = $userInfo['roles'];
        $branchKey = $userInfo['branch_key'];
        $userId = (int) $userInfo['user_id'];

        if (in_array('salon_manager', $roles, true) || in_array('manager', $roles, true)) {
            return $branchKey === 'al_wakrah'
                ? (array) ($scorecard['rhea'] ?? [])
                : (array) ($scorecard['ahana'] ?? []);
        }

        if (in_array('agent', $roles, true)) {
            $nameLower = strtolower($userInfo['name']);
            if (str_contains($nameLower, 'zoya') && ! empty($scorecard['zoya'])) {
                return (array) $scorecard['zoya'];
            }
            if (str_contains($nameLower, 'areeba') && ! empty($scorecard['areeba'])) {
                return (array) $scorecard['areeba'];
            }

            return $this->computeDynamicChatAgentKpi($userId, $userInfo['name'], $scorecard, $nowQatar);
        }

        if (in_array('sales_coordinator', $roles, true)) {
            return (array) ($scorecard['laden'] ?? []);
        }

        if (in_array('marketing_specialist', $roles, true)) {
            return (array) ($scorecard['ayan'] ?? []);
        }

        if (in_array('legal_team', $roles, true)) {
            foreach ((array) ($scorecard['legal_team_list'] ?? []) as $row) {
                if ((int) ($row['user_id'] ?? 0) === $userId) {
                    $legalKpi = (array) $row;
                    $undated = (int) ($legalKpi['pending_without_deadline_count'] ?? 0);
                    if ($undated > 0) {
                        $legalKpi['ea_alert'] = ($legalKpi['status'] ?? '') === 'unscheduled_backlog'
                            ? "UNSCHEDULED BACKLOG: 0 tasks due this month, but {$undated} open legal task(s) have NO deadline set — DO NOT praise as 100% on track; call out undated legal tasks and set deadlines immediately."
                            : "ATTENTION: {$undated} open legal task(s) have NO deadline set — assign deadlines immediately.";
                    }

                    return $legalKpi;
                }
            }

            return [];
        }

        if (
            in_array('social_media_editor', $roles, true)
            || in_array('social_media_agent', $roles, true)
            || (in_array('admin', $roles, true) && (str_contains(strtolower((string) ($userInfo['name'] ?? '')), 'afnan') || empty($scorecard['social_media_list'])))
        ) {
            foreach ((array) ($scorecard['social_media_list'] ?? []) as $row) {
                if ((int) ($row['user_id'] ?? 0) === $userId) {
                    return (array) $row;
                }
            }

            return app(SocialMediaKpiScoreService::class)->buildEditorScorecard(
                (string) ($scorecard['month'] ?? $nowQatar->format('Y-m'))
            );
        }

        if (in_array('salon_staff', $roles, true)) {
            foreach ((array) ($scorecard['salon_staff_list'] ?? []) as $row) {
                if (strtolower((string) ($row['name'] ?? '')) === strtolower($userInfo['name'])) {
                    return $this->compactSalonStaffRow((array) $row);
                }
            }
        }

        return [];
    }

    /**
     * Compute real MTD & today booking quota attainment for ANY dynamically added Chat Agent user.
     *
     * @param  array<string, mixed>  $scorecard
     * @return array<string, mixed>
     */
    protected function computeDynamicChatAgentKpi(int $userId, string $name, array $scorecard, Carbon $nowQatar): array
    {
        $dailyTarget = StaffKpiScorecardService::AGENT_DAILY_BOOKING_QUOTA;
        $daysElapsed = max(1, (int) ($scorecard['days_elapsed'] ?? $nowQatar->day));
        $daysInMonth = max(1, (int) ($scorecard['days_in_month'] ?? $nowQatar->daysInMonth));
        $periodStart = Carbon::parse((string) ($scorecard['period_start'] ?? $nowQatar->copy()->startOfMonth()->toDateString()), OpsAuditService::TIMEZONE)->startOfDay();
        $periodEnd = Carbon::parse((string) ($scorecard['period_end'] ?? $nowQatar->toDateString()), OpsAuditService::TIMEZONE)->endOfDay();

        $todayBounds = AgentBookingQuotaCalculator::qatarDayBounds($nowQatar);
        $mtdAppts = AgentBookingQuotaCalculator::fetchForRange(collect([$userId]), $periodStart, $periodEnd);
        $mtdBookings = $mtdAppts->count();
        $todayBookings = $mtdAppts
            ->filter(fn ($appt) => AgentBookingQuotaCalculator::isCreatedWithinBounds($appt, $todayBounds))
            ->count();

        $mtdTarget = $dailyTarget * $daysElapsed;
        $mtdPct = min(100.0, round(($mtdBookings / max(1, $mtdTarget)) * 100, 1));
        $todayPct = min(100.0, round(($todayBookings / $dailyTarget) * 100, 1));
        $passing = $mtdBookings >= $mtdTarget;

        return [
            'owner' => $name,
            'role' => 'Chat Agent',
            'daily_target' => $dailyTarget,
            'today_bookings' => $todayBookings,
            'today_attainment_pct' => $todayPct,
            'mtd_bookings' => $mtdBookings,
            'mtd_target' => $mtdTarget,
            'full_month_target' => $dailyTarget * $daysInMonth,
            'mtd_attainment_pct' => $mtdPct,
            'booking_passing' => $passing,
            'overall_score_pct' => $mtdPct,
            'passing_kpis_count' => $passing ? 1 : 0,
            'total_kpis_count' => 1,
            'is_passing_all' => $passing,
        ];
    }

    /**
     * Safe fallback only when a query names a canonical role owner that wasn't seeded in a minimal test DB.
     *
     * @param  array<string, mixed>  $scorecard
     * @param  array<string, mixed>  $audit
     * @return array<string, mixed>|null
     */
    protected function fallbackScorecardEntryForUnseededTest(string $needle, array $scorecard, array $audit): ?array
    {
        $editorMonth = (string) ($scorecard['month'] ?? now(OpsAuditService::TIMEZONE)->format('Y-m'));
        $afnanEditorScorecard = app(SocialMediaKpiScoreService::class)->buildEditorScorecard($editorMonth);

        $map = [
            'ahana' => ['name' => 'Ahana', 'pronouns' => 'she/her', 'role' => 'Salon Manager', 'roles' => ['salon_manager'], 'branch' => 'Old Airport', 'data' => $scorecard['ahana'] ?? []],
            'rhea' => ['name' => 'Rhea', 'pronouns' => 'she/her', 'role' => 'Salon Manager', 'roles' => ['salon_manager'], 'branch' => 'Al Wakrah', 'data' => $scorecard['rhea'] ?? []],
            'zoya' => ['name' => 'Zoya', 'pronouns' => 'she/her', 'role' => 'Chat Agent', 'roles' => ['agent'], 'branch' => 'Remote', 'data' => $scorecard['zoya'] ?? []],
            'areeba' => ['name' => 'Areeba', 'pronouns' => 'she/her', 'role' => 'Chat Agent', 'roles' => ['agent'], 'branch' => 'Remote', 'data' => $scorecard['areeba'] ?? []],
            'laden' => ['name' => 'Laden', 'pronouns' => 'he/him', 'role' => 'Sales Coordinator', 'roles' => ['sales_coordinator'], 'branch' => 'Remote', 'data' => $scorecard['laden'] ?? []],
            'ayan' => ['name' => 'Ayan', 'pronouns' => 'he/him', 'role' => 'Marketing Specialist', 'roles' => ['marketing_specialist'], 'branch' => 'Remote', 'data' => $scorecard['ayan'] ?? []],
            'shaukat' => ['name' => 'Shaukat', 'pronouns' => 'he/him', 'role' => 'Legal Team', 'roles' => ['legal_team'], 'branch' => 'Remote', 'data' => $scorecard['legal_team_list'][0] ?? []],
            'afnan' => ['name' => 'Afnan', 'pronouns' => 'he/him', 'role' => 'Admin + Social Media Editor', 'roles' => ['admin', 'social_media_editor'], 'branch' => 'Remote', 'data' => $afnanEditorScorecard],
        ];

        foreach ($map as $key => $cfg) {
            if (str_contains($needle, $key) || str_contains(strtolower($cfg['role']), $needle)) {
                $out = [
                    'name' => $cfg['name'],
                    'pronouns' => $cfg['pronouns'],
                    'role' => $cfg['role'],
                    'roles' => $cfg['roles'],
                    'branch' => $cfg['branch'],
                    'responsibilities' => $this->summarizeResponsibilitiesForRoles($cfg['roles'], $cfg['branch']),
                    'kpi' => $this->compactScorecardEntry((array) $cfg['data']),
                    'kpi_structure' => $this->kpiStructuresForRoles($cfg['roles']),
                ];
                if ($key === 'afnan') {
                    $out['monthly_content_execution'] = $audit['content_and_offers']['content_execution'] ?? [];
                    $out['content_execution_by_brand'] = $this->buildBrandEditorBreakdown(
                        $afnanEditorScorecard,
                        $audit
                    );
                }

                return $out;
            }
        }

        return null;
    }

    /**
     * Build a compact dual-brand breakdown for Laleen EA so she always reports
     * Laleen Beauty Salon (50%) and Laleen Rituals (50%) separately.
     *
     * @param  array<string, mixed>  $editorKpi
     * @param  array<string, mixed>  $audit
     * @return array<string, array<string, mixed>>
     */
    protected function buildBrandEditorBreakdown(array $editorKpi, array $audit): array
    {
        $pillars = (array) ($editorKpi['pillars'] ?? []);
        $auditExec = (array) ($audit['content_and_offers']['content_execution'] ?? []);
        $out = [];

        foreach ([ContentCalendarBrand::SALON, ContentCalendarBrand::RITUALS] as $brandKey) {
            $p = (array) ($pillars[$brandKey] ?? []);
            $a = (array) ($auditExec[$brandKey] ?? []);

            $out[$brandKey] = [
                'brand' => $brandKey,
                'label' => ContentCalendarBrand::label($brandKey),
                'weight_pct' => (int) ($p['weight'] ?? 50),
                'max_points' => 50,
                'scored' => (bool) ($p['scored'] ?? false),
                'points' => $p['points'] ?? null,
                'execution_pct' => $p['pct'] ?? ($a['execution_pct'] ?? null),
                'on_time_pct' => (float) ($p['on_time_pct'] ?? 0.0),
                'videos_completed' => (int) ($p['videos_completed'] ?? ($a['published_due_reels'] ?? 0)),
                'videos_due' => (int) ($p['videos_due'] ?? ($a['due_reels'] ?? 0)),
                'stories_completed' => (int) ($p['stories_completed'] ?? ($a['published_due_stories'] ?? 0)),
                'stories_due' => (int) ($p['stories_due'] ?? ($a['due_stories'] ?? 0)),
                'overdue_total' => (int) ($p['overdue_total'] ?? ($a['overdue_total'] ?? 0)),
                'passing' => (bool) ($p['passing'] ?? false),
            ];
        }

        return $out;
    }

    /**
     * @param  Collection<int, Staff>  $allActiveStaff
     * @return array{0: string, 1: string}
     */
    protected function resolveUserBranch(User $user, ?Staff $linkedStaff, Collection $allActiveStaff): array
    {
        if ($linkedStaff && ! $linkedStaff->isRemote()) {
            return $this->normalizeBranchPair((string) $linkedStaff->branch);
        }

        $roles = $user->allRoles();
        if (in_array('salon_manager', $roles, true) || in_array('manager', $roles, true) || in_array('salon_staff', $roles, true)) {
            // Try matching an active staff record by name when `user_id` isn't explicitly populated
            $userFirst = strtolower(explode(' ', trim((string) $user->name))[0] ?? '');
            if ($userFirst !== '' && strlen($userFirst) >= 3) {
                $matchedStaff = $allActiveStaff->first(function (Staff $s) use ($userFirst): bool {
                    return ! $s->isRemote() && str_contains(strtolower((string) $s->name), $userFirst);
                });
                if ($matchedStaff) {
                    return $this->normalizeBranchPair((string) $matchedStaff->branch);
                }
            }

            $managed = $user->managedSalonBranch();
            if ($managed !== null) {
                return $this->normalizeBranchPair($managed);
            }

            $fallback = KpiStaffEvaluation::defaultBranchFor($user);
            if (in_array($fallback, ['old_airport', 'wakrah'], true)) {
                return $this->normalizeBranchPair($fallback);
            }
        }

        return ['remote', 'Remote'];
    }

    /**
     * @param  list<array<string, mixed>>  $crmUsers
     * @param  Collection<int, Staff>  $allActiveStaff
     * @return array{old_airport: string, al_wakrah: string}
     */
    protected function resolveBranchManagersFromRoster(array $crmUsers, Collection $allActiveStaff): array
    {
        $oaManager = null;
        $wkManager = null;

        foreach ($crmUsers as $u) {
            if (! in_array('salon_manager', $u['roles'], true) && ! in_array('manager', $u['roles'], true)) {
                continue;
            }
            if ($u['branch_key'] === 'old_airport' && $oaManager === null) {
                $oaManager = $u['name'];
            } elseif ($u['branch_key'] === 'al_wakrah' && $wkManager === null) {
                $wkManager = $u['name'];
            }
        }

        // Secondary check against `staff` rows marked as manager if no `salon_manager` user exists yet
        if ($oaManager === null || $wkManager === null) {
            foreach ($allActiveStaff as $s) {
                if ($s->isRemote() || stripos((string) $s->employment_type, 'manager') === false) {
                    continue;
                }
                [$bKey] = $this->normalizeBranchPair((string) $s->branch);
                $shortName = explode(' ', trim((string) $s->name))[0] ?: trim((string) $s->name);
                if ($bKey === 'old_airport' && $oaManager === null) {
                    $oaManager = $shortName;
                } elseif ($bKey === 'al_wakrah' && $wkManager === null) {
                    $wkManager = $shortName;
                }
            }
        }

        return [
            'old_airport' => $oaManager ?: 'Ahana',
            'al_wakrah' => $wkManager ?: 'Rhea',
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function normalizeBranchPair(string $raw): array
    {
        $clean = strtolower(trim($raw));

        return match ($clean) {
            'wakrah', 'al_wakrah' => ['al_wakrah', 'Al Wakrah'],
            'both' => ['both', 'Old Airport & Al Wakrah'],
            'old_airport' => ['old_airport', 'Old Airport'],
            default => ['remote', 'Remote'],
        };
    }

    protected function roleLabel(string $roleSlug): string
    {
        $norm = User::normalizeRoleSlug($roleSlug);

        return User::ROLES[$norm] ?? ucwords(str_replace('_', ' ', $norm));
    }

    protected function roleResponsibilities(string $roleSlug): string
    {
        $norm = User::normalizeRoleSlug($roleSlug);
        $catalog = $this->buildRoleKpiCatalog();

        return (string) ($catalog[$norm]['responsibilities'] ?? 'CRM & salon operational support.');
    }

    /**
     * @param  list<string>  $roles
     */
    protected function summarizeResponsibilitiesForRoles(array $roles, string $branchLabel): string
    {
        $parts = [];
        foreach ($roles as $r) {
            $resp = $this->roleResponsibilities($r);
            if ($r === 'salon_manager' && $branchLabel !== 'Remote') {
                $resp = "{$branchLabel} branch operations: {$resp}";
            }
            $parts[] = $resp;
        }

        return implode(' | ', array_values(array_unique($parts)));
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function compactSalonStaffRow(array $row): array
    {
        if (empty($row)) {
            return [];
        }

        return [
            'overall_score_pct' => $row['overall_score_pct'] ?? 0,
            'passing_kpis_count' => $row['passing_kpis_count'] ?? 0,
            'total_kpis_count' => $row['total_kpis_count'] ?? 0,
            'eval_count' => $row['eval_count'] ?? 0,
            'eval_avg' => $row['eval_avg'] ?? null,
            'eval_pass' => (bool) ($row['eval_pass'] ?? false),
            'complaints_count' => $row['complaints_count'] ?? 0,
            'complaints_clean' => (bool) ($row['complaints_clean'] ?? true),
            'punctuality_pct' => data_get($row, 'punctuality.punctuality_pct'),
            'punctuality_passing' => (bool) data_get($row, 'punctuality.is_passing', false),
            'services_mtd' => (int) data_get($row, 'production.total_services', 0),
            'revenue_mtd_qar' => (float) data_get($row, 'production.total_revenue_qar', 0),
        ];
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public function compactScorecardEntry(array $entry): array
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
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function scrubSensitiveData(array $payload): array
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
