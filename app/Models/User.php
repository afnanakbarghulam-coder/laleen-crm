<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable, HasRoles {
        HasRoles::hasRole as protected spatieHasRole;
        HasRoles::hasAnyRole as protected spatieHasAnyRole;
    }

    public const DEFAULT_CONTRACT_PIN = '2456';

    /**
     * Active first-class CRM roles shown in the Roles & Access role picker.
     *
     * @var array<string, string>
     */
    public const ACTIVE_ROLES = [
        'admin' => 'Admin',
        'ops_lead' => 'Ops Lead',
        'sales_coordinator' => 'Sales Coordinator',
        'salon_manager' => 'Salon Manager',
        'agent' => 'Chat Agent',
        'salon_staff' => 'Salon Staff',
        'marketing_specialist' => 'Marketing Specialist',
        'social_media_editor' => 'Social Media Editor',
        'social_media_agent' => 'Social Media Agent',
        'legal_team' => 'Legal Team',
    ];

    /**
     * Retired legacy roles hidden from new-account pickers and flagged for reassignment
     * when held by an existing account.
     *
     * @var array<string, string>
     */
    public const LEGACY_ROLES = [
        'social_media_specialist' => 'Social Media Specialist',
        'manager' => 'Manager',
        'staff' => 'Staff',
        'user' => 'User',
    ];

    /**
     * Remote roles that always auto-default to Remote (is_remote = true, branch = null)
     * and are strictly excluded from Enhanced Calendar specialist columns/dropdowns.
     *
     * @var list<string>
     */
    public const REMOTE_ROLES = [
        'agent',
        'sales_coordinator',
        'ops_lead',
        'marketing_specialist',
        'social_media_editor',
        'social_media_agent',
        'social_media_specialist',
        'legal_team',
    ];

    /**
     * Branch-assigned salon roles that require a physical branch (Old Airport or Al Wakrah).
     *
     * @var list<string>
     */
    public const BRANCH_ROLES = [
        'salon_manager',
        'salon_staff',
    ];

    /**
     * Roles eligible for Annual / Sick Leave self-service tracking and requests.
     *
     * @var list<string>
     */
    public const LEAVE_ELIGIBLE_ROLES = [
        'salon_manager',
        'salon_staff',
    ];

    /**
     * Canonical CRM role registry (active + legacy) for validation and label lookup.
     *
     * @var array<string, string>
     */
    public const ROLES = [
        'admin' => 'Admin',
        'ops_lead' => 'Ops Lead',
        'sales_coordinator' => 'Sales Coordinator',
        'salon_manager' => 'Salon Manager',
        'agent' => 'Chat Agent',
        'salon_staff' => 'Salon Staff',
        'marketing_specialist' => 'Marketing Specialist',
        'social_media_editor' => 'Social Media Editor',
        'social_media_agent' => 'Social Media Agent',
        'social_media_specialist' => 'Social Media Specialist',
        'legal_team' => 'Legal Team',
        'manager' => 'Manager',
        'staff' => 'Staff',
        'user' => 'User',
    ];

    /**
     * Complete 16-module registry in exact global sidebar order.
     *
     * @var array<string, string>
     */
    public const MODULES = [
        'dashboard' => 'Dashboard',
        'command_center' => 'AI Chief of Staff',
        'leads' => 'Leads',
        'bookings' => 'Bookings',
        'calendar' => 'Enhanced Calendar',
        'finance' => 'Finance',
        'clients' => 'Clients',
        'staff' => 'Staff Management',
        'services' => 'Services',
        'products' => 'Products',
        'stock' => 'Stock',
        'kpis' => 'KPIs',
        'operations' => 'Operations',
        'ecommerce' => 'Ecommerce',
        'legal_tasks' => 'Legal Tasks',
        'guide' => 'CRM Guide & SOPs',
    ];

    /**
     * Smart default per-module permission presets for each role in Staff Access.
     * Levels: 'none' (No Access), 'view' (View Only), 'edit' (Full Edit).
     *
     * @var array<string, array<string, string>>
     */
    public const ROLE_PERMISSION_PRESETS = [
        'admin' => [
            'dashboard' => 'edit',
            'command_center' => 'edit',
            'leads' => 'edit',
            'bookings' => 'edit',
            'calendar' => 'edit',
            'finance' => 'edit',
            'clients' => 'edit',
            'staff' => 'edit',
            'services' => 'edit',
            'products' => 'edit',
            'stock' => 'edit',
            'kpis' => 'edit',
            'operations' => 'edit',
            'ecommerce' => 'edit',
            'legal_tasks' => 'edit',
            'guide' => 'edit',
        ],
        'ops_lead' => [
            'dashboard' => 'view',
            'command_center' => 'none',
            'leads' => 'none',
            'bookings' => 'none',
            'calendar' => 'none',
            'finance' => 'none',
            'clients' => 'none',
            'staff' => 'edit',
            'services' => 'view',
            'products' => 'view',
            'stock' => 'edit',
            'kpis' => 'view',
            'operations' => 'edit',
            'ecommerce' => 'none',
            'legal_tasks' => 'edit',
            'guide' => 'view',
        ],
        'sales_coordinator' => [
            'dashboard' => 'view',
            'command_center' => 'none',
            'leads' => 'edit',
            'bookings' => 'edit',
            'calendar' => 'edit',
            'finance' => 'none',
            'clients' => 'edit',
            'staff' => 'view',
            'services' => 'view',
            'products' => 'view',
            'stock' => 'none',
            'kpis' => 'view',
            'operations' => 'view',
            'ecommerce' => 'none',
            'legal_tasks' => 'none',
            'guide' => 'view',
        ],
        'salon_manager' => [
            'dashboard' => 'view',
            'command_center' => 'none',
            'leads' => 'none',
            'bookings' => 'edit',
            'calendar' => 'edit',
            'finance' => 'none',
            'clients' => 'edit',
            'staff' => 'edit',
            'services' => 'view',
            'products' => 'view',
            'stock' => 'edit',
            'kpis' => 'edit',
            'operations' => 'edit',
            'ecommerce' => 'none',
            'legal_tasks' => 'none',
            'guide' => 'view',
        ],
        'manager' => [
            'dashboard' => 'view',
            'command_center' => 'none',
            'leads' => 'none',
            'bookings' => 'edit',
            'calendar' => 'edit',
            'finance' => 'none',
            'clients' => 'edit',
            'staff' => 'view',
            'services' => 'view',
            'products' => 'view',
            'stock' => 'none',
            'kpis' => 'edit',
            'operations' => 'edit',
            'ecommerce' => 'none',
            'legal_tasks' => 'none',
            'guide' => 'view',
        ],
        'agent' => [
            'dashboard' => 'view',
            'command_center' => 'none',
            'leads' => 'edit',
            'bookings' => 'edit',
            'calendar' => 'edit',
            'finance' => 'none',
            'clients' => 'edit',
            'staff' => 'none',
            'services' => 'view',
            'products' => 'view',
            'stock' => 'none',
            'kpis' => 'view',
            'operations' => 'view',
            'ecommerce' => 'none',
            'legal_tasks' => 'none',
            'guide' => 'view',
        ],
        'marketing_specialist' => [
            'dashboard' => 'view',
            'command_center' => 'none',
            'leads' => 'edit',
            'bookings' => 'none',
            'calendar' => 'none',
            'finance' => 'none',
            'clients' => 'view',
            'staff' => 'none',
            'services' => 'view',
            'products' => 'view',
            'stock' => 'none',
            'kpis' => 'edit',
            'operations' => 'edit',
            'ecommerce' => 'edit',
            'legal_tasks' => 'none',
            'guide' => 'view',
        ],
        'social_media_editor' => [
            'dashboard' => 'none',
            'command_center' => 'none',
            'leads' => 'none',
            'bookings' => 'none',
            'calendar' => 'none',
            'finance' => 'none',
            'clients' => 'none',
            'staff' => 'none',
            'services' => 'view',
            'products' => 'view',
            'stock' => 'none',
            'kpis' => 'edit',
            'operations' => 'edit',
            'ecommerce' => 'none',
            'legal_tasks' => 'none',
            'guide' => 'view',
        ],
        'social_media_agent' => [
            'dashboard' => 'none',
            'command_center' => 'none',
            'leads' => 'edit',
            'bookings' => 'none',
            'calendar' => 'none',
            'finance' => 'none',
            'clients' => 'none',
            'staff' => 'none',
            'services' => 'view',
            'products' => 'view',
            'stock' => 'none',
            'kpis' => 'edit',
            'operations' => 'edit',
            'ecommerce' => 'none',
            'legal_tasks' => 'none',
            'guide' => 'view',
        ],
        'social_media_specialist' => [
            'dashboard' => 'none',
            'command_center' => 'none',
            'leads' => 'edit',
            'bookings' => 'none',
            'calendar' => 'none',
            'finance' => 'none',
            'clients' => 'none',
            'staff' => 'none',
            'services' => 'view',
            'products' => 'view',
            'stock' => 'none',
            'kpis' => 'edit',
            'operations' => 'edit',
            'ecommerce' => 'none',
            'legal_tasks' => 'none',
            'guide' => 'view',
        ],
        'legal_team' => [
            'dashboard' => 'none',
            'command_center' => 'none',
            'leads' => 'none',
            'bookings' => 'none',
            'calendar' => 'none',
            'finance' => 'none',
            'clients' => 'none',
            'staff' => 'none',
            'services' => 'none',
            'products' => 'none',
            'stock' => 'none',
            'kpis' => 'none',
            'operations' => 'none',
            'ecommerce' => 'none',
            'legal_tasks' => 'edit',
            'guide' => 'none',
        ],
        'staff' => [
            'dashboard' => 'view',
            'command_center' => 'none',
            'leads' => 'none',
            'bookings' => 'edit',
            'calendar' => 'edit',
            'finance' => 'none',
            'clients' => 'edit',
            'staff' => 'none',
            'services' => 'view',
            'products' => 'view',
            'stock' => 'none',
            'kpis' => 'none',
            'operations' => 'none',
            'ecommerce' => 'none',
            'legal_tasks' => 'none',
            'guide' => 'view',
        ],
        'salon_staff' => [
            'dashboard' => 'none',
            'command_center' => 'none',
            'leads' => 'none',
            'bookings' => 'none',
            'calendar' => 'none',
            'finance' => 'none',
            'clients' => 'none',
            'staff' => 'none',
            'services' => 'none',
            'products' => 'none',
            'stock' => 'none',
            'kpis' => 'none',
            'operations' => 'none',
            'ecommerce' => 'none',
            'legal_tasks' => 'none',
            'guide' => 'none',
        ],
        'user' => [
            'dashboard' => 'view',
            'command_center' => 'none',
            'leads' => 'none',
            'bookings' => 'none',
            'calendar' => 'none',
            'finance' => 'none',
            'clients' => 'none',
            'staff' => 'none',
            'services' => 'none',
            'products' => 'none',
            'stock' => 'none',
            'kpis' => 'none',
            'operations' => 'none',
            'ecommerce' => 'none',
            'legal_tasks' => 'none',
            'guide' => 'view',
        ],
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'additional_roles',
        'is_active',
        'permissions',
        'profile_photo',
        'contract_pin',
    ];

    /**
     * Default attribute values matching the database schema defaults.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'contract_pin',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'additional_roles' => 'array',
            'permissions' => 'array',
        ];
    }

    /**
     * Normalize a role slug or human label (e.g. "Social Media Editor" -> "social_media_editor",
     * "Chat Agent" -> "agent") into a canonical lowercase slug.
     */
    public static function normalizeRoleSlug(?string $role): string
    {
        $clean = strtolower(trim((string) $role));
        if ($clean === '') {
            return '';
        }

        $slug = (string) preg_replace('/[\s\-]+/', '_', $clean);

        return match ($slug) {
            'chat_agent' => 'agent',
            'operations_lead', 'operations_manager' => 'ops_lead',
            default => $slug,
        };
    }

    /**
     * Normalize, validate, and deduplicate an `additional_roles` input array,
     * excluding whichever role is currently assigned as the primary `role`.
     *
     * @return list<string>
     */
    public static function normalizeAdditionalRoles(mixed $raw, ?string $primaryRole = null): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : array_filter(array_map('trim', explode(',', $raw)));
        }

        if (! is_array($raw)) {
            return [];
        }

        $primary = self::normalizeRoleSlug($primaryRole);
        $valid = self::validRoleSlugs();
        $clean = [];

        foreach ($raw as $item) {
            $slug = self::normalizeRoleSlug(is_string($item) ? $item : (string) $item);
            if ($slug === '' || $slug === $primary || ! in_array($slug, $valid, true)) {
                continue;
            }
            if (! in_array($slug, $clean, true)) {
                $clean[] = $slug;
            }
        }

        return $clean;
    }

    /**
     * Secondary roles held by this user (deduplicated, excluding primary `role`).
     *
     * @return list<string>
     */
    public function additionalRoles(): array
    {
        return self::normalizeAdditionalRoles($this->additional_roles, (string) $this->role);
    }

    /**
     * Unique union of this user's primary `role` + `additional_roles`.
     *
     * @return list<string>
     */
    public function allRoles(): array
    {
        $roles = [];
        $primary = self::normalizeRoleSlug((string) $this->role);
        if ($primary !== '') {
            $roles[] = $primary;
        }

        foreach ($this->additionalRoles() as $extra) {
            if (! in_array($extra, $roles, true)) {
                $roles[] = $extra;
            }
        }

        return $roles;
    }

    /**
     * Check whether the user holds the given role (as primary OR additional role),
     * with clean compatibility fallback for Spatie Role objects.
     */
    public function hasRole($roles, ?string $guard = null): bool
    {
        $all = $this->allRoles();

        if (is_string($roles)) {
            $parts = str_contains($roles, '|') ? explode('|', $roles) : [$roles];
            foreach ($parts as $part) {
                $slug = self::normalizeRoleSlug($part);
                if ($slug !== '' && in_array($slug, $all, true)) {
                    return true;
                }
            }

            return false;
        }

        if (is_array($roles)) {
            foreach ($roles as $item) {
                if (is_string($item)) {
                    $slug = self::normalizeRoleSlug($item);
                    if ($slug !== '' && in_array($slug, $all, true)) {
                        return true;
                    }
                }
            }

            return false;
        }

        return $this->spatieHasRole($roles, $guard);
    }

    /**
     * Check whether the user holds ANY of the provided roles (as primary OR additional role).
     */
    public function hasAnyRole(...$roles): bool
    {
        $flat = [];
        foreach ($roles as $entry) {
            if (is_array($entry)) {
                foreach ($entry as $sub) {
                    $flat[] = $sub;
                }
            } elseif ($entry instanceof \Illuminate\Support\Collection) {
                foreach ($entry->all() as $sub) {
                    $flat[] = $sub;
                }
            } else {
                $flat[] = $entry;
            }
        }

        $all = $this->allRoles();
        $hasStringArg = false;

        foreach ($flat as $item) {
            if (is_string($item)) {
                $hasStringArg = true;
                $parts = str_contains($item, '|') ? explode('|', $item) : [$item];
                foreach ($parts as $part) {
                    $slug = self::normalizeRoleSlug($part);
                    if ($slug !== '' && in_array($slug, $all, true)) {
                        return true;
                    }
                }
            }
        }

        if ($hasStringArg) {
            return false;
        }

        return $this->spatieHasAnyRole(...$roles);
    }

    /**
     * Scope query to users holding `$role` as either primary `role` OR in `additional_roles`.
     */
    public function scopeWithRole(Builder $query, string $role): Builder
    {
        return $this->scopeWithAnyRole($query, [$role]);
    }

    /**
     * Scope query to users holding ANY of `$roles` as either primary `role` OR in `additional_roles`.
     * Works identically on MySQL 8.4 (`JSON_CONTAINS`) and SQLite (`LIKE '%"slug"%'`).
     *
     * @param  list<string>  $roles
     */
    public function scopeWithAnyRole(Builder $query, array $roles): Builder
    {
        $cleanRoles = array_values(array_unique(array_filter(array_map(
            static fn ($r) => self::normalizeRoleSlug((string) $r),
            $roles
        ))));

        if (empty($cleanRoles)) {
            return $query->whereRaw('1 = 0');
        }

        $driver = $query->getConnection()->getDriverName();
        $hasAdditionalCol = \Illuminate\Support\Facades\Schema::hasColumn($this->getTable(), 'additional_roles');

        return $query->where(function (Builder $q) use ($cleanRoles, $driver, $hasAdditionalCol) {
            $q->whereIn('role', $cleanRoles);

            if ($hasAdditionalCol) {
                foreach ($cleanRoles as $r) {
                    if (in_array($driver, ['mysql', 'mariadb'], true)) {
                        $q->orWhereRaw('JSON_CONTAINS(additional_roles, ?)', [json_encode($r)]);
                    } else {
                        $q->orWhere('additional_roles', 'like', '%"' . $r . '"%');
                    }
                }
            }
        });
    }

    /**
     * Return all valid role slugs accepted by Staff Access and access sync.
     *
     * @return list<string>
     */
    public static function validRoleSlugs(): array
    {
        return array_keys(self::ROLES);
    }

    public static function isLegacyRole(?string $role): bool
    {
        return array_key_exists(strtolower(trim((string) $role)), self::LEGACY_ROLES);
    }

    public static function isRemoteRole(?string $role): bool
    {
        return in_array(strtolower(trim((string) $role)), self::REMOTE_ROLES, true);
    }

    public static function isBranchRole(?string $role): bool
    {
        return in_array(strtolower(trim((string) $role)), self::BRANCH_ROLES, true);
    }

    /**
     * Only branch-assigned Salon Managers and Salon Staff are eligible for
     * Annual / Sick Leave self-service tracking and requests.
     */
    public function isLeaveEligible(): bool
    {
        return $this->hasAnyRole(self::LEAVE_ELIGIBLE_ROLES);
    }

    public function isOpsLead(): bool
    {
        return $this->hasRole('ops_lead');
    }

    public function isSalesCoordinator(): bool
    {
        return $this->hasRole('sales_coordinator');
    }

    public function isSalonManager(): bool
    {
        return $this->hasRole('salon_manager');
    }

    /**
     * Resolve the physical salon branch ('old_airport' or 'wakrah') when this account is a
     * branch-scoped Salon Manager. Returns null for Admins and non-branch HQ roles.
     */
    public function managedSalonBranch(): ?string
    {
        if ($this->isAdmin()) {
            return null;
        }

        if (! $this->hasAnyRole(['salon_manager', 'manager'])) {
            return null;
        }

        $linkedStaff = $this->relationLoaded('staff') ? $this->staff : $this->staff()->first();
        if ($linkedStaff && !$linkedStaff->isRemote()) {
            $rawBranch = strtolower(trim((string) $linkedStaff->branch));
            if (in_array($rawBranch, ['old_airport', 'wakrah'], true)) {
                return $rawBranch;
            }
            if ($rawBranch === 'al_wakrah') {
                return 'wakrah';
            }
        }

        $fallback = KpiStaffEvaluation::defaultBranchFor($this);

        return in_array($fallback, ['old_airport', 'wakrah'], true) ? $fallback : null;
    }

    public function isChatAgent(): bool
    {
        return $this->hasRole('agent');
    }

    public function isLegalTeam(): bool
    {
        return ! $this->isAdmin() && $this->hasRole('legal_team') && count($this->allRoles()) === 1;
    }

    public function isSocialMediaEditor(): bool
    {
        return $this->hasRole('social_media_editor');
    }

    public function isSocialMediaAgent(): bool
    {
        return $this->hasRole('social_media_agent');
    }

    public function isLegacySocialMediaSpecialist(): bool
    {
        return $this->hasRole('social_media_specialist');
    }

    public function isSocialMediaTeam(): bool
    {
        return $this->isSocialMediaEditor()
            || $this->isSocialMediaAgent()
            || $this->isLegacySocialMediaSpecialist();
    }

    /**
     * All active operational roles (salon + remote) can view active Monthly Offers read-only.
     * Legal Team remains strictly isolated to Legal Tasks only.
     */
    public function canViewMonthlyOffers(): bool
    {
        return $this->isAdmin() || !$this->isLegalTeam();
    }

    /**
     * Whether this user may upload, replace, or delete promotional Graphic Posts on Monthly Offers.
     * Granted to Admin, full `services` editors, Social Media Editor, and Marketing Specialist.
     * Denied for Chat Agent, Salon Manager (read-only services), Salon Staff, and Legal Team.
     */
    public function canManageMonthlyOfferGraphics(): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        if ($this->isLegalTeam() || $this->isSalonStaff()) {
            return false;
        }

        return $this->canEdit('services')
            || $this->hasAnyRole(['social_media_editor', 'marketing_specialist']);
    }

    /**
     * Whether this user may access the Monthly Offers Execution & Assets drawer controls,
     * update inline sales-plan statuses/quotas, and upload/replace/delete offer flyers.
     */
    public function canManageMonthlyOfferPlan(): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        if ($this->isLegalTeam() || $this->isSalonStaff()) {
            return false;
        }

        return $this->canEdit('services')
            || $this->hasAnyRole([
                'ops_lead',
                'marketing_specialist',
                'social_media_editor',
                'sales_coordinator',
            ]);
    }

    /**
     * Whether this user may add, edit, or reorder treatment steps on catalog services
     * via PATCH /services/{service}/steps without exposing pricing or delete controls.
     */
    public function canEditServiceSteps(): bool
    {
        if ($this->isLegalTeam() || $this->isSalonStaff()) {
            return false;
        }

        return $this->isAdmin()
            || $this->canEdit('services')
            || $this->isSalesCoordinator()
            || $this->isChatAgent()
            || $this->isSalonManager();
    }

    /**
     * Admins and branch-assigned Salon Managers can access Blind End-of-Day Close in Finance -> Sales Ledger.
     */
    public function canAccessBlindEodClose(): bool
    {
        return $this->isAdmin() || $this->isSalonManager();
    }

    /**
     * Canonical EOD/Stock branch key ('old_airport' | 'al_wakrah') for a branch-scoped Salon Manager,
     * or null for Admins and HQ roles.
     */
    public function managedCanonicalBranch(): ?string
    {
        $managed = $this->managedSalonBranch();
        if ($managed === null) {
            return null;
        }

        return $managed === 'wakrah' ? 'al_wakrah' : $managed;
    }

    /**
     * Format a role slug into its clean human-readable display label.
     */
    public static function roleLabel(?string $role): string
    {
        $clean = strtolower(trim((string) $role));
        if (isset(self::ROLES[$clean])) {
            return self::ROLES[$clean];
        }

        return $clean !== '' ? ucwords(str_replace(['_', '-'], ' ', $clean)) : 'User';
    }

    public function roleBadgeLabel(): string
    {
        return self::roleLabel($this->role);
    }

    /**
     * Normalize canonical or verbose permission level inputs into 'none' | 'view' | 'edit'.
     */
    public static function normalizePermissionLevel(?string $level): string
    {
        return match (strtolower(trim((string) $level))) {
            'edit', 'full_edit' => 'edit',
            'view', 'view_only' => 'view',
            default => 'none',
        };
    }

    /**
     * Normalize module aliases ('staff_management' <-> 'staff').
     */
    public static function canonicalModuleKey(string $module): string
    {
        $clean = strtolower(trim($module));

        return match ($clean) {
            'staff_management' => 'staff',
            default => $clean,
        };
    }

    /**
     * Return the smart default 14-module permissions map for a given role.
     *
     * @return array<string, string>
     */
    public static function defaultPermissionsForRole(?string $role): array
    {
        $cleanRole = strtolower(trim((string) $role));
        $preset = self::ROLE_PERMISSION_PRESETS[$cleanRole] ?? self::ROLE_PERMISSION_PRESETS['user'];

        $resolved = [];
        foreach (array_keys(self::MODULES) as $slug) {
            $resolved[$slug] = self::normalizePermissionLevel($preset[$slug] ?? 'none');
        }

        return $resolved;
    }

    public function leads()
    {
        return $this->hasMany(Lead::class, 'assigned_agent_id');
    }

    public function staff()
    {
        return $this->hasOne(Staff::class, 'user_id');
    }

    public function contracts()
    {
        return $this->hasMany(StaffContract::class, 'user_id');
    }

    public function setContractPin(string $pin): void
    {
        $this->forceFill([
            'contract_pin' => Hash::make($pin),
        ])->save();
    }

    public function hasCustomContractPin(): bool
    {
        return !empty($this->contract_pin);
    }

    public function verifyContractPin(string $inputPin): bool
    {
        $cleanInput = trim($inputPin);
        if (!preg_match('/^\d{4}$/', $cleanInput)) {
            return false;
        }

        $stored = (string) ($this->contract_pin ?? '');
        if ($stored === '') {
            return hash_equals(self::DEFAULT_CONTRACT_PIN, $cleanInput);
        }

        if (str_starts_with($stored, '$2y$') || str_starts_with($stored, '$2a$') || str_starts_with($stored, '$argon2')) {
            return Hash::check($cleanInput, $stored);
        }

        return hash_equals($stored, $cleanInput);
    }

    /**
     * Only this specific admin account may manage Staff Access (provisioning
     * other staff logins/roles) — a narrower gate than the general 'admin' role.
     */
    public function isSuperAdmin(): bool
    {
        return $this->hasRole('admin') && $this->email === 'afnanakbarghulam@gmail.com';
    }

    /**
     * Determine whether this account holds full Admin / Owner privileges
     * (either as primary role OR as an additional role).
     */
    public function isAdmin(): bool
    {
        return $this->hasAnyRole(['admin', 'owner', 'super_admin'])
            || $this->isSuperAdmin();
    }

    /**
     * Determine whether this account is a self-service Salon Staff portal user
     * (beautician / specialist) strictly isolated from operational CRM modules.
     */
    public function isSalonStaff(): bool
    {
        return ! $this->isAdmin()
            && self::normalizeRoleSlug((string) $this->role) === 'salon_staff'
            && empty($this->additionalRoles());
    }

    /**
     * Admins always have full access to every module; everyone else is
     * governed by their per-module permission ('none', 'view', or 'edit'),
     * with safe backward-compatibility fallbacks for records whose saved
     * JSON predates newly added module keys ('dashboard', 'guide', 'calendar').
     *
     * @param  list<string>  $visited
     */
    public function permissionLevel(string $module, array $visited = []): string
    {
        if ($this->isAdmin()) {
            return 'edit';
        }

        if ($this->isSalonStaff()) {
            return 'none';
        }

        $perms = is_array($this->permissions) ? $this->permissions : [];
        $key = self::canonicalModuleKey($module);

        // AI Chief of Staff (Command Center) is strictly Admin-only.
        if ($key === 'command_center') {
            return 'none';
        }

        if (array_key_exists($key, $perms)) {
            return self::normalizePermissionLevel((string) $perms[$key]);
        }

        // Legacy alias compatibility: existing DB/test records may store 'staff_management'
        if ($key === 'staff' && array_key_exists('staff_management', $perms)) {
            return self::normalizePermissionLevel((string) $perms['staff_management']);
        }

        // Legal Team accounts with no explicit permissions JSON fall back strictly to their preset (Legal Tasks only)
        if ($this->isLegalTeam()) {
            return self::normalizePermissionLevel(self::ROLE_PERMISSION_PRESETS['legal_team'][$key] ?? 'none');
        }

        // Backward-compatibility guardrail for records saved before the 16-module registry:
        return match ($key) {
            'dashboard', 'guide' => 'view',
            'calendar' => !in_array('calendar', $visited, true)
                ? $this->permissionLevel('bookings', array_merge($visited, ['calendar']))
                : 'none',
            'operations' => !in_array('operations', $visited, true)
                ? $this->permissionLevel('kpis', array_merge($visited, ['operations']))
                : 'none',
            'stock' => in_array(strtolower(trim((string) $this->role)), ['salon_manager', 'ops_lead'], true)
                ? 'edit'
                : 'none',
            default => 'none',
        };
    }

    /**
     * Effective 14-module permission map for populating Edit User forms cleanly.
     *
     * @return array<string, string>
     */
    public function effectivePermissionsMap(): array
    {
        $map = [];
        foreach (array_keys(self::MODULES) as $slug) {
            $map[$slug] = $this->permissionLevel($slug);
        }

        return $map;
    }

    public function canView(string $module): bool
    {
        return in_array($this->permissionLevel($module), ['view', 'edit'], true);
    }

    public function canEdit(string $module): bool
    {
        return $this->permissionLevel($module) === 'edit';
    }

    /**
     * Resolve the first accessible URL for login redirects and brand navigation
     * when a user has Dashboard set to No Access.
     */
    public function defaultLandingUrl(): string
    {
        if ($this->isSalonStaff()) {
            return Route::has('portal.profile') ? route('portal.profile') : '/my-profile';
        }

        $candidates = [
            'dashboard' => 'dashboard',
            'kpis' => 'kpi.hub',
            'operations' => 'operations.index',
            'leads' => 'leads.index',
            'calendar' => 'appointments.calendar',
            'bookings' => 'appointments.index',
            'ecommerce' => 'ecommerce.index',
            'clients' => 'customers.index',
            'services' => 'services.index',
            'products' => 'products.index',
            'stock' => 'stock.index',
            'staff' => 'staffs.index',
            'finance' => 'appointments.revenue.index',
            'command_center' => 'command-center.index',
            'legal_tasks' => 'legal.tasks.index',
            'guide' => 'guide.index',
        ];

        foreach ($candidates as $module => $routeName) {
            if ($this->canView($module) && Route::has($routeName)) {
                return route($routeName);
            }
        }

        return Route::has('profile.edit') ? route('profile.edit') : '/profile';
    }
}
