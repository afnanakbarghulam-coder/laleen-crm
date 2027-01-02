<?php

namespace App\Services\Ea;

use App\Models\KpiStaffEvaluation;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Single Source of Truth for Laleen EA's Strict Chain of Command.
 *
 * Organization Hierarchy:
 *   Co-Owners (Afnan Akbar & Sundus)
 *     -> Laleen EA (AI Chief of Staff)
 *       -> 6 Direct Reports (Department Heads ONLY):
 *          1. Ahana                (Old Airport Branch Manager — `salon_manager`)
 *          2. Rhea                 (Al Wakrah Branch Manager   — `salon_manager`)
 *          3. Laden Khan           (Sales & CS Coordinator     — `sales_coordinator`)
 *          4. Ayan                 (Paid Ads & Growth          — `marketing_specialist`)
 *          5. Minal Abid Hussain   (Social Media Agent         — `social_media_agent`)
 *          6. Shaukat Ansari       (Legal & Compliance         — `legal_team`)
 *
 * Strict Routing Rules:
 *  - Laleen EA NEVER opens EA Management Inbox threads directly to Chat Agents (`Areeba`, `Zoya`)
 *    or Branch Floor Staff (`salon_staff` / stylists / receptionists).
 *  - Any concern, trigger, or tool call targeting a Chat Agent routes strictly to Laden Khan.
 *  - Any concern, trigger, or tool call targeting Old Airport floor staff routes strictly to Ahana.
 *  - Any concern, trigger, or tool call targeting Al Wakrah floor staff routes strictly to Rhea.
 */
class EaChainOfCommandResolver
{
    /**
     * Exact CRM roles representing Laleen EA's 6 direct reports (Department Heads).
     *
     * @var list<string>
     */
    public const DIRECT_REPORT_ROLES = [
        'salon_manager',
        'sales_coordinator',
        'marketing_specialist',
        'social_media_agent',
        'legal_team',
    ];

    /**
     * Legacy manager role alias accepted when attached to a physical branch manager.
     *
     * @var list<string>
     */
    public const LEGACY_MANAGER_ROLES = [
        'manager',
    ];

    public function __construct(
        private readonly EaRosterAndKpiTelemetryService $rosterService
    ) {
    }

    /**
     * True ONLY when the given active user is one of Laleen EA's 6 direct reports
     * (never Admin/Owner, never Chat Agent `agent`, never Floor Staff `salon_staff`).
     */
    public function isDirectReport(?User $user): bool
    {
        if (! $user || ! $user->is_active || $user->isAdmin()) {
            return false;
        }

        if (
            EaRosterAndKpiTelemetryService::isLegacyRetiredName((string) $user->name)
            || EaRosterAndKpiTelemetryService::isCoOwnerName((string) $user->name)
        ) {
            return false;
        }

        $roles = $user->allRoles();
        if (in_array('admin', $roles, true) || in_array('owner', $roles, true)) {
            return false;
        }

        foreach (array_merge(self::DIRECT_REPORT_ROLES, self::LEGACY_MANAGER_ROLES) as $allowed) {
            if (in_array($allowed, $roles, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return ONLY Laleen EA's active direct reports from the CRM database
     * (Ahana, Rhea, Laden, Ayan, Minal, Shaukat). Strictly excludes Admins/Owners,
     * Chat Agents (`Areeba`, `Zoya`), and Branch Floor Staff (`salon_staff`).
     *
     * @return Collection<int, User>
     */
    public function directReportUsers(?Carbon $nowQatar = null): Collection
    {
        if (! Schema::hasTable('users')) {
            return collect();
        }

        $roster = $this->rosterService->activeRoster($nowQatar);
        $candidateIds = [];

        foreach (($roster['crm_users'] ?? []) as $u) {
            $roles = (array) ($u['roles'] ?? []);
            if (in_array('admin', $roles, true) || in_array('owner', $roles, true)) {
                continue;
            }
            if (empty(array_intersect($roles, array_merge(self::DIRECT_REPORT_ROLES, self::LEGACY_MANAGER_ROLES)))) {
                continue;
            }
            $candidateIds[] = (int) $u['user_id'];
        }

        if (empty($candidateIds)) {
            return collect();
        }

        return User::query()
            ->whereIn('id', array_values(array_unique($candidateIds)))
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->filter(fn (User $user) => $this->isDirectReport($user))
            ->values();
    }

    /**
     * Resolve active Chat Agent users (`agent` role, e.g. Areeba & Zoya) strictly for reading
     * their live CRM queues to report upward to Laden Khan — NEVER to open EA threads directly to them.
     *
     * @return Collection<int, User>
     */
    public function activeChatAgents(?Carbon $nowQatar = null): Collection
    {
        if (! Schema::hasTable('users')) {
            return collect();
        }

        $roster = $this->rosterService->activeRoster($nowQatar);
        $agentIds = [];

        foreach (($roster['crm_users'] ?? []) as $u) {
            $roles = (array) ($u['roles'] ?? []);
            if (in_array('agent', $roles, true) && ! in_array('admin', $roles, true)) {
                $agentIds[] = (int) $u['user_id'];
            }
        }

        if (empty($agentIds)) {
            return collect();
        }

        return User::query()
            ->whereIn('id', array_values(array_unique($agentIds)))
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    /**
     * Resolve Laden Khan (`sales_coordinator`) dynamically from active CRM users.
     */
    public function resolveSalesCoordinator(?Carbon $nowQatar = null): ?User
    {
        $roster = $this->rosterService->activeRoster($nowQatar);
        $crmUsers = $roster['crm_users'] ?? [];
        $usersById = $this->loadUsersById($crmUsers);

        foreach ($crmUsers as $u) {
            if (in_array('sales_coordinator', (array) ($u['roles'] ?? []), true)) {
                $user = $usersById->get($u['user_id']);
                if ($user && $this->isDirectReport($user)) {
                    return $user;
                }
            }
        }

        foreach ($crmUsers as $u) {
            if (stripos((string) ($u['name'] ?? ''), 'laden') !== false) {
                $user = $usersById->get($u['user_id']);
                if ($user && $this->isDirectReport($user)) {
                    return $user;
                }
            }
        }

        return null;
    }

    /**
     * Resolve the active Branch Manager for Old Airport (`Ahana`) or Al Wakrah (`Rhea`).
     */
    public function resolveBranchManager(string $branchKey, ?Carbon $nowQatar = null): ?User
    {
        $normBranch = str_contains(strtolower(trim($branchKey)), 'wakrah') ? 'wakrah' : 'old_airport';
        $rosterBranchKey = $normBranch === 'wakrah' ? 'al_wakrah' : 'old_airport';

        $roster = $this->rosterService->activeRoster($nowQatar);
        $crmUsers = $roster['crm_users'] ?? [];
        $usersById = $this->loadUsersById($crmUsers);

        foreach ($crmUsers as $u) {
            $roles = (array) ($u['roles'] ?? []);
            if (! in_array('salon_manager', $roles, true) && ! in_array('manager', $roles, true)) {
                continue;
            }
            $uBranch = (string) ($u['branch_key'] ?? '');
            if ($uBranch === $rosterBranchKey || $uBranch === $normBranch) {
                $user = $usersById->get($u['user_id']);
                if ($user && $this->isDirectReport($user)) {
                    return $user;
                }
            }
        }

        foreach ($crmUsers as $u) {
            $roles = (array) ($u['roles'] ?? []);
            if (! in_array('salon_manager', $roles, true) && ! in_array('manager', $roles, true)) {
                continue;
            }
            $user = $usersById->get($u['user_id']);
            if ($user && $this->isDirectReport($user) && KpiStaffEvaluation::defaultBranchFor($user) === $normBranch) {
                return $user;
            }
        }

        return null;
    }

    /**
     * Resolve the active Social Media Agent (`Minal Abid Hussain`).
     */
    public function resolveSocialMediaAgent(?Carbon $nowQatar = null): ?User
    {
        $roster = $this->rosterService->activeRoster($nowQatar);
        $crmUsers = $roster['crm_users'] ?? [];
        $usersById = $this->loadUsersById($crmUsers);

        foreach ($crmUsers as $u) {
            if (in_array('social_media_agent', (array) ($u['roles'] ?? []), true)) {
                $user = $usersById->get($u['user_id']);
                if ($user && $this->isDirectReport($user)) {
                    return $user;
                }
            }
        }

        return null;
    }

    /**
     * Enforce strict Chain of Command routing for any requested target name, role, or staff member.
     *
     * - Direct report (`Ahana`, `Rhea`, `Laden`, `Ayan`, `Minal`, `Shaukat`) -> delivered directly.
     * - Owner / Admin (`Afnan Akbar`, `Sundus`, or self-aliases like "me"/"Owner") -> permitted ONLY
     *   when `$allowOwnerRecipient = true` (explicit Owner-authorized action items / personal reminders).
     * - Chat Agent (`Zoya`, `Areeba`, or "chat team"/"chat agents") -> automatically routed to `Laden Khan`.
     * - Branch Floor Staff (`salon_staff` user OR `staff` stylist record at Old Airport / Al Wakrah)
     *   -> automatically routed to `Ahana` (Old Airport) or `Rhea` (Al Wakrah).
     *
     * @return array{
     *   ok: bool,
     *   recipient: ?User,
     *   is_owner_recipient?: bool,
     *   routed_via_manager: bool,
     *   subject_name: ?string,
     *   subject_role: ?string,
     *   branch_label: ?string,
     *   routing_reason: ?string,
     *   error: ?string
     * }
     */
    public function resolveRecipientForTarget(
        string $needleRaw,
        ?Carbon $nowQatar = null,
        bool $allowOwnerRecipient = false,
        ?User $actor = null
    ): array {
        $needle = trim($needleRaw);
        $needleLower = strtolower($needle);

        if ($needleLower === '') {
            return $this->errorResult('A target direct report, owner, or team member name is required.');
        }

        // Normalize Owner wrapper formats such as "Owner (Afnan Akbar)" or "Co-Owner (Sundus)"
        $unwrappedNeedleLower = $needleLower;
        if (preg_match('/^(?:co-?owner|owner|admin)\s*\(([^)]+)\)$/i', $needleLower, $om)) {
            $unwrappedNeedleLower = strtolower(trim($om[1]));
        }

        // 0a. Explicit Owner self-reference aliases (only permitted when Owner-authorized)
        if (in_array($needleLower, ['me', 'myself', 'owner', 'admin', 'my inbox', 'my ea inbox', 'my ea management inbox', 'owner inbox'], true)) {
            if (! $allowOwnerRecipient) {
                return $this->errorResult("Chain of Command: Laleen EA only opens autonomous staff threads for her 6 direct reports (" . $this->directReportNamesList($nowQatar) . ').');
            }

            $ownerUser = $this->resolveOwnerUser($actor);
            if ($ownerUser) {
                return [
                    'ok' => true,
                    'recipient' => $ownerUser,
                    'is_owner_recipient' => true,
                    'routed_via_manager' => false,
                    'subject_name' => null,
                    'subject_role' => 'Owner / Admin',
                    'branch_label' => null,
                    'routing_reason' => null,
                    'error' => null,
                ];
            }
        }

        // 0. Generic chat team aliases -> route straight to Laden Khan
        if (preg_match('/\b(chat\s+agent|chat\s+agents|chat\s+team|cs\s+agents|sales\s+agents)\b/i', $needleLower) === 1) {
            $laden = $this->resolveSalesCoordinator($nowQatar);
            if ($laden) {
                return [
                    'ok' => true,
                    'recipient' => $laden,
                    'routed_via_manager' => true,
                    'subject_name' => 'Chat Agents (Areeba & Zoya)',
                    'subject_role' => 'Chat Team',
                    'branch_label' => null,
                    'routing_reason' => "Chain of Command: Chat team concerns route strictly through {$laden->name} (Sales & CS Coordinator).",
                    'error' => null,
                ];
            }
        }

        // 1. Try resolving an active CRM User first
        $matchedUser = $this->findActiveCrmUser($unwrappedNeedleLower, $nowQatar);

        if ($matchedUser) {
            // 1a. Target is already one of EA's 6 direct reports -> deliver directly
            if ($this->isDirectReport($matchedUser)) {
                return [
                    'ok' => true,
                    'recipient' => $matchedUser,
                    'routed_via_manager' => false,
                    'subject_name' => null,
                    'subject_role' => null,
                    'branch_label' => null,
                    'routing_reason' => null,
                    'error' => null,
                ];
            }

            $roles = $matchedUser->allRoles();

            // 1b. Target is a Chat Agent (`agent`, e.g. Zoya or Areeba) -> Route strictly to Laden Khan
            if (in_array('agent', $roles, true)) {
                $laden = $this->resolveSalesCoordinator($nowQatar);
                if (! $laden) {
                    return $this->errorResult("Chain of Command blocked direct thread to Chat Agent {$matchedUser->name}, and no active Sales & CS Coordinator (Laden) was found to route to.");
                }

                return [
                    'ok' => true,
                    'recipient' => $laden,
                    'routed_via_manager' => true,
                    'subject_name' => (string) $matchedUser->name,
                    'subject_role' => 'Chat Agent',
                    'branch_label' => null,
                    'routing_reason' => "Chain of Command: Chat Agent ({$matchedUser->name}) concerns route strictly through {$laden->name} (Sales & CS Coordinator).",
                    'error' => null,
                ];
            }

            // 1c. Target is Branch Floor Staff (`salon_staff` or physical branch staff user) -> Route strictly to Ahana or Rhea
            $staffProfile = Schema::hasTable('staff')
                ? Staff::query()->where('user_id', $matchedUser->id)->first(['id', 'name', 'branch', 'is_remote'])
                : null;

            if (in_array('salon_staff', $roles, true) || ($staffProfile && ! $staffProfile->isRemote())) {
                $branchKey = $this->normalizeBranchFromStaff($staffProfile?->branch);
                $branchLabel = $branchKey === 'wakrah' ? 'Al Wakrah' : 'Old Airport';
                $manager = $this->resolveBranchManager($branchKey, $nowQatar);

                if (! $manager) {
                    return $this->errorResult("Chain of Command blocked direct thread to {$branchLabel} floor staff ({$matchedUser->name}), and no active {$branchLabel} Branch Manager was found.");
                }

                return [
                    'ok' => true,
                    'recipient' => $manager,
                    'routed_via_manager' => true,
                    'subject_name' => (string) $matchedUser->name,
                    'subject_role' => 'Branch Floor Staff',
                    'branch_label' => $branchLabel,
                    'routing_reason' => "Chain of Command: {$branchLabel} floor staff ({$matchedUser->name}) concerns route strictly through Branch Manager {$manager->name}.",
                    'error' => null,
                ];
            }

            // 1d. Target is an Owner / Admin (Afnan / Sundus)
            // Permitted when explicitly requested by the Owner (`$allowOwnerRecipient = true`);
            // blocked for autonomous/staff-level routing so staff never assign inbox tasks to Owners.
            if ($matchedUser->isAdmin() || in_array('admin', $roles, true) || in_array('owner', $roles, true)) {
                if ($allowOwnerRecipient) {
                    return [
                        'ok' => true,
                        'recipient' => $matchedUser,
                        'is_owner_recipient' => true,
                        'routed_via_manager' => false,
                        'subject_name' => null,
                        'subject_role' => EaRosterAndKpiTelemetryService::isCoOwnerName((string) $matchedUser->name) ? 'Co-Owner' : 'Owner',
                        'branch_label' => null,
                        'routing_reason' => null,
                        'error' => null,
                    ];
                }

                return $this->errorResult("Chain of Command: {$matchedUser->name} is an Owner/Admin. Laleen EA only opens EA Management Inbox threads for her 6 direct reports (" . $this->directReportNamesList($nowQatar) . ').');
            }
        }

        // 2. Check physical salon floor staff table (`staff`) — stylists often do not have CRM User logins
        if (Schema::hasTable('staff')) {
            $matchedStaff = Staff::query()
                ->where(function ($q) use ($needleLower) {
                    $q->whereRaw('LOWER(TRIM(name)) = ?', [$needleLower])
                        ->orWhereRaw('LOWER(name) LIKE ?', ['%' . $needleLower . '%']);
                })
                ->orderBy('id')
                ->first(['id', 'user_id', 'name', 'branch', 'is_remote']);

            if ($matchedStaff) {
                if ($matchedStaff->isRemote()) {
                    // Remote staff without direct-report user -> route chat/sales to Laden
                    $laden = $this->resolveSalesCoordinator($nowQatar);
                    if ($laden) {
                        return [
                            'ok' => true,
                            'recipient' => $laden,
                            'routed_via_manager' => true,
                            'subject_name' => (string) $matchedStaff->name,
                            'subject_role' => 'Remote Staff',
                            'branch_label' => null,
                            'routing_reason' => "Chain of Command: routed {$matchedStaff->name} concern through {$laden->name}.",
                            'error' => null,
                        ];
                    }
                } else {
                    $branchKey = $this->normalizeBranchFromStaff($matchedStaff->branch);
                    $branchLabel = $branchKey === 'wakrah' ? 'Al Wakrah' : 'Old Airport';
                    $manager = $this->resolveBranchManager($branchKey, $nowQatar);

                    if (! $manager) {
                        return $this->errorResult("Chain of Command blocked direct thread to {$branchLabel} stylist ({$matchedStaff->name}), and no active {$branchLabel} Branch Manager was found.");
                    }

                    return [
                        'ok' => true,
                        'recipient' => $manager,
                        'routed_via_manager' => true,
                        'subject_name' => (string) $matchedStaff->name,
                        'subject_role' => 'Branch Floor Staff',
                        'branch_label' => $branchLabel,
                        'routing_reason' => "Chain of Command: {$branchLabel} floor staff ({$matchedStaff->name}) concerns route strictly through Branch Manager {$manager->name}.",
                        'error' => null,
                    ];
                }
            }
        }

        $directNames = $this->directReportNamesList($nowQatar);

        return $this->errorResult("Could not find an active team member matching \"{$needleRaw}\". Laleen EA's 6 direct reports are: {$directNames}.");
    }

    public function directReportNamesList(?Carbon $nowQatar = null): string
    {
        $names = $this->directReportUsers($nowQatar)->pluck('name')->all();

        return ! empty($names)
            ? implode(', ', $names)
            : 'Ahana, Rhea, Laden Khan, Ayan, Minal Abid Hussain, Shaukat Ansari';
    }

    protected function resolveOwnerUser(?User $actor = null): ?User
    {
        if (! Schema::hasTable('users')) {
            return null;
        }

        if ($actor && $actor->is_active) {
            $actorRoles = $actor->allRoles();
            if ($actor->isAdmin() || in_array('admin', $actorRoles, true) || in_array('owner', $actorRoles, true)) {
                return $actor;
            }
        }

        $admins = User::query()
            ->where(function ($q) {
                $q->where('is_active', true)->orWhereNull('is_active');
            })
            ->orderBy('id')
            ->get()
            ->filter(function (User $u): bool {
                $roles = $u->allRoles();

                return $u->isAdmin() || in_array('admin', $roles, true) || in_array('owner', $roles, true);
            })
            ->values();

        $afnan = $admins->first(fn (User $u) => stripos((string) $u->name, 'afnan') !== false);

        return $afnan ?: $admins->first();
    }

    protected function findActiveCrmUser(string $needleLower, ?Carbon $nowQatar): ?User
    {
        if (! Schema::hasTable('users')) {
            return null;
        }

        $member = $this->rosterService->findActiveMember($needleLower, $nowQatar);
        if ($member && ! empty($member['user_id'])) {
            $user = User::query()->where('is_active', true)->find((int) $member['user_id']);
            if ($user && ! EaRosterAndKpiTelemetryService::isLegacyRetiredName((string) $user->name)) {
                return $user;
            }
        }

        $users = User::query()
            ->where(function ($q) {
                $q->where('is_active', true)->orWhereNull('is_active');
            })
            ->orderBy('id')
            ->get();

        foreach ($users as $u) {
            if (EaRosterAndKpiTelemetryService::isLegacyRetiredName((string) $u->name)) {
                continue;
            }
            $nameLower = strtolower(trim((string) $u->name));
            $emailLocal = strtolower(trim(explode('@', (string) ($u->email ?? ''))[0] ?? ''));
            if (
                $nameLower === $needleLower
                || str_contains($nameLower, $needleLower)
                || ($emailLocal !== '' && str_contains($emailLocal, $needleLower))
            ) {
                return $u;
            }
        }

        return null;
    }

    protected function normalizeBranchFromStaff(?string $branch): string
    {
        $raw = strtolower(trim((string) $branch));

        return str_contains($raw, 'wakrah') ? 'wakrah' : 'old_airport';
    }

    /**
     * @param  list<array<string, mixed>>  $crmUsers
     * @return Collection<int, User>
     */
    protected function loadUsersById(array $crmUsers): Collection
    {
        $ids = array_values(array_unique(array_filter(array_column($crmUsers, 'user_id'))));
        if (empty($ids) || ! Schema::hasTable('users')) {
            return collect();
        }

        return User::query()
            ->whereIn('id', $ids)
            ->where('is_active', true)
            ->get()
            ->keyBy('id');
    }

    /**
     * @return array{ok: false, recipient: null, routed_via_manager: false, subject_name: null, subject_role: null, branch_label: null, routing_reason: null, error: string}
     */
    protected function errorResult(string $message): array
    {
        return [
            'ok' => false,
            'recipient' => null,
            'routed_via_manager' => false,
            'subject_name' => null,
            'subject_role' => null,
            'branch_label' => null,
            'routing_reason' => null,
            'error' => $message,
        ];
    }
}
