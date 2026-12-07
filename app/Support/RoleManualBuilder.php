<?php

namespace App\Support;

use App\Models\SocialMediaInfluencerCollab;
use App\Models\SocialMediaKpiSetting;
use App\Models\StaffAttendance;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * Single Source of Truth for Laleen Ops CRM Role Manuals across:
 *   - `/guide` (Role & SOP Guides)
 *   - `/my-profile` (`? Role Manuals` slide-over drawer for isolated `salon_staff`)
 *   - `/legal-tasks` (`? Role Manuals` slide-over drawer for isolated `legal_team`)
 *
 * Design guarantees:
 *   - Resolves strictly by canonical `User::ACTIVE_ROLES` keys (zero employee name hardcoding).
 *   - Auto-syncs configurable targets from `SocialMediaKpiSetting` and live KPI service constants.
 *   - Displays readable CRM paths for every role while strictly gating clickable URLs to the
 *     logged-in viewer's actual permissions (zero 403 clicks, zero portal-isolation bypass).
 */
class RoleManualBuilder
{
    /**
     * Role metadata in clean operational display order (all 10 active roles in `User::ACTIVE_ROLES`).
     *
     * @var array<string, array{label: string, short_label: string, icon: string}>
     */
    public const ROLE_META = [
        'social_media_editor' => [
            'label' => 'Social Media Editor',
            'short_label' => 'SM Editor',
            'icon' => 'bx-movie-play',
        ],
        'social_media_agent' => [
            'label' => 'Social Media Agent',
            'short_label' => 'SM Agent',
            'icon' => 'bx-message-square-dots',
        ],
        'marketing_specialist' => [
            'label' => 'Marketing Specialist',
            'short_label' => 'Marketing',
            'icon' => 'bx-bullseye',
        ],
        'agent' => [
            'label' => 'Chat Agent',
            'short_label' => 'Chat Agent',
            'icon' => 'bx-chat',
        ],
        'sales_coordinator' => [
            'label' => 'Sales Coordinator',
            'short_label' => 'Sales Coord.',
            'icon' => 'bx-trending-up',
        ],
        'salon_manager' => [
            'label' => 'Salon Manager',
            'short_label' => 'Salon Manager',
            'icon' => 'bx-store',
        ],
        'ops_lead' => [
            'label' => 'Ops Lead',
            'short_label' => 'Ops Lead',
            'icon' => 'bx-radar',
        ],
        'salon_staff' => [
            'label' => 'Salon Staff',
            'short_label' => 'Salon Staff',
            'icon' => 'bx-spa',
        ],
        'legal_team' => [
            'label' => 'Legal Team',
            'short_label' => 'Legal Team',
            'icon' => 'bx-check-shield',
        ],
        'admin' => [
            'label' => 'Admin',
            'short_label' => 'Admin',
            'icon' => 'bx-crown',
        ],
    ];

    /**
     * Backward-compatible aliases mapping legacy role slugs & old `?preview_role=` params
     * cleanly onto canonical active role keys.
     *
     * @var array<string, string>
     */
    public const ROLE_ALIASES = [
        'owner' => 'admin',
        'super_admin' => 'admin',
        'branch_manager' => 'salon_manager',
        'manager' => 'salon_manager',
        'frontdesk' => 'salon_manager',
        'front_desk' => 'salon_manager',
        'marketing' => 'marketing_specialist',
        'ecommerce' => 'marketing_specialist',
        'social_media_specialist' => 'social_media_editor',
        'chat_agent' => 'agent',
        'staff' => 'salon_staff',
    ];

    /**
     * Safely escape copy and convert `[[Button]]` tokens into sleek inline UI pills.
     */
    public static function renderInlineChips(string $text): string
    {
        $escaped = e($text);

        return (string) preg_replace(
            '/\[\[(.+?)\]\]/',
            '<span class="g-ui-pill">$1</span>',
            $escaped
        );
    }

    /**
     * Resolve a User account's canonical active role key strictly from `$user->role`
     * (never matching employee names).
     */
    public function resolveUserRoleKey(User $user): string
    {
        if ($user->isAdmin()) {
            return 'admin';
        }

        $raw = strtolower(trim((string) $user->role));
        if (array_key_exists($raw, self::ROLE_META)) {
            return $raw;
        }

        if (isset(self::ROLE_ALIASES[$raw])) {
            return self::ROLE_ALIASES[$raw];
        }

        // Fallback for retired generic 'user' role based purely on module access
        if ($user->canView('ecommerce')) {
            return 'marketing_specialist';
        }
        if ($user->canView('leads')) {
            return 'agent';
        }
        if ($user->canView('bookings')) {
            return 'salon_manager';
        }
        if ($user->canView('legal_tasks')) {
            return 'legal_team';
        }

        return 'agent';
    }

    /**
     * Resolve an explicit requested role slug (from `?role=` or legacy `?preview_role=`),
     * falling back cleanly to the viewer's own canonical active role key.
     */
    public function resolveRequestedRoleKey(?string $requested, User $viewer): string
    {
        $clean = strtolower(trim((string) $requested));
        if ($clean === '' || $clean === 'all') {
            return $this->resolveUserRoleKey($viewer);
        }

        if (array_key_exists($clean, self::ROLE_META)) {
            return $clean;
        }

        if (isset(self::ROLE_ALIASES[$clean])) {
            return self::ROLE_ALIASES[$clean];
        }

        return $this->resolveUserRoleKey($viewer);
    }

    /**
     * Return ordered switcher pill metadata for all 10 active roles, highlighting the viewer's own role.
     *
     * @return list<array{key: string, label: string, short_label: string, icon: string, is_own: bool}>
     */
    public function roleSwitcherItems(User $viewer): array
    {
        $ownKey = $this->resolveUserRoleKey($viewer);
        $items = [];

        foreach (self::ROLE_META as $key => $meta) {
            $items[] = [
                'key' => $key,
                'label' => $meta['label'],
                'short_label' => $meta['short_label'],
                'icon' => $meta['icon'],
                'is_own' => $key === $ownKey,
            ];
        }

        return $items;
    }

    /**
     * Build a single role manual tailored with live KPI settings and viewer-authorized deep links.
     *
     * @return array<string, mixed>
     */
    public function buildManual(string $roleKey, User $viewer): array
    {
        $canonicalKey = array_key_exists($roleKey, self::ROLE_META)
            ? $roleKey
            : $this->resolveUserRoleKey($viewer);
        $ownRoleKey = $this->resolveUserRoleKey($viewer);
        $targets = $this->resolveLiveTargets();

        $manual = match ($canonicalKey) {
            'social_media_editor' => $this->buildSocialMediaEditorManual($viewer, $targets),
            'social_media_agent' => $this->buildSocialMediaAgentManual($viewer, $targets),
            'marketing_specialist' => $this->buildMarketingSpecialistManual($viewer, $targets),
            'agent' => $this->buildChatAgentManual($viewer, $targets),
            'sales_coordinator' => $this->buildSalesCoordinatorManual($viewer, $targets),
            'salon_manager' => $this->buildSalonManagerManual($viewer, $targets),
            'ops_lead' => $this->buildOpsLeadManual($viewer, $targets),
            'salon_staff' => $this->buildSalonStaffManual($viewer, $targets),
            'legal_team' => $this->buildLegalTeamManual($viewer, $targets),
            'admin' => $this->buildAdminManual($viewer, $targets),
        };

        $meta = self::ROLE_META[$canonicalKey];
        $manual['role_key'] = $canonicalKey;
        $manual['label'] = $meta['label'];
        $manual['short_label'] = $meta['short_label'];
        $manual['icon'] = $meta['icon'];
        $manual['is_own_role'] = $canonicalKey === $ownRoleKey;

        return $manual;
    }

    /**
     * Build all 10 role manuals for client-side instant switching inside isolated portal drawers.
     *
     * @return array<string, array<string, mixed>>
     */
    public function buildAllForViewer(User $viewer): array
    {
        $targets = $this->resolveLiveTargets();
        $ownRoleKey = $this->resolveUserRoleKey($viewer);
        $manuals = [];

        foreach (array_keys(self::ROLE_META) as $key) {
            $manual = match ($key) {
                'social_media_editor' => $this->buildSocialMediaEditorManual($viewer, $targets),
                'social_media_agent' => $this->buildSocialMediaAgentManual($viewer, $targets),
                'marketing_specialist' => $this->buildMarketingSpecialistManual($viewer, $targets),
                'agent' => $this->buildChatAgentManual($viewer, $targets),
                'sales_coordinator' => $this->buildSalesCoordinatorManual($viewer, $targets),
                'salon_manager' => $this->buildSalonManagerManual($viewer, $targets),
                'ops_lead' => $this->buildOpsLeadManual($viewer, $targets),
                'salon_staff' => $this->buildSalonStaffManual($viewer, $targets),
                'legal_team' => $this->buildLegalTeamManual($viewer, $targets),
                'admin' => $this->buildAdminManual($viewer, $targets),
            };

            $meta = self::ROLE_META[$key];
            $manual['role_key'] = $key;
            $manual['label'] = $meta['label'];
            $manual['short_label'] = $meta['short_label'];
            $manual['icon'] = $meta['icon'];
            $manual['is_own_role'] = $key === $ownRoleKey;

            $manuals[$key] = $manual;
        }

        return $manuals;
    }

    /**
     * Pull configurable KPI targets live from `SocialMediaKpiSetting` and canonical KPI services
     * so manuals always stay 100% synced with active CRM configuration.
     *
     * @return array<string, mixed>
     */
    private function resolveLiveTargets(): array
    {
        $monthKey = now('Asia/Qatar')->format('Y-m');
        $setting = Schema::hasTable('social_media_kpi_settings')
            ? SocialMediaKpiSetting::resolveEffective($monthKey, null)
            : SocialMediaKpiSetting::defaultInstance($monthKey, null);

        $infPerBranch = max(1, (int) ($setting->influencers_per_branch_target ?? SocialMediaInfluencerCollab::BRANCH_MONTHLY_TARGET));
        $inboundTarget = $setting->inbound_queries_target;
        $isBaseline = (bool) $setting->is_baseline_month || $inboundTarget === null || (int) $inboundTarget <= 0;

        return [
            'monthly_videos_target' => $setting->monthlyVideosTarget(),
            'daily_stories_target' => $setting->dailyStoriesTarget(),
            'inf_per_branch_target' => $infPerBranch,
            'inf_total_target' => $infPerBranch * 2,
            'inbound_queries_target' => $isBaseline ? null : (int) $inboundTarget,
            'is_baseline_month' => $isBaseline,
            'editor_weight_calendar' => SocialMediaKpiScoreService::EDITOR_WEIGHT_CALENDAR,
            'editor_weight_videos' => SocialMediaKpiScoreService::EDITOR_CALENDAR_WEIGHT_VIDEOS,
            'editor_weight_stories' => SocialMediaKpiScoreService::EDITOR_CALENDAR_WEIGHT_STORIES,
            'editor_weight_on_time' => SocialMediaKpiScoreService::EDITOR_CALENDAR_WEIGHT_ON_TIME,
            'editor_weight_graphics' => SocialMediaKpiScoreService::EDITOR_WEIGHT_GRAPHICS,
            'editor_weight_assets' => SocialMediaKpiScoreService::EDITOR_WEIGHT_ASSETS,
            'agent_weight_inbound' => SocialMediaKpiScoreService::AGENT_WEIGHT_INBOUND_QUERIES,
            'agent_weight_influencers' => SocialMediaKpiScoreService::AGENT_WEIGHT_INFLUENCERS,
            'agent_weight_dm' => SocialMediaKpiScoreService::AGENT_WEIGHT_DM_SLA,
            'branch_ad_target_qar' => (int) round(StaffKpiScorecardService::AYAN_BRANCH_AD_REVENUE_TARGET_QAR),
            'combined_ad_target_qar' => (int) round(StaffKpiScorecardService::AYAN_COMBINED_AD_REVENUE_TARGET_QAR),
            'ad_conversion_target_pct' => (int) round(StaffKpiScorecardService::AYAN_AD_CONVERSION_TARGET_PCT),
            'chat_agent_daily_quota' => StaffKpiScorecardService::AGENT_DAILY_BOOKING_QUOTA,
            'sales_team_daily_quota' => StaffKpiScorecardService::LADEN_DAILY_BOOKING_QUOTA,
            'chat_qa_target_pct' => (int) round(StaffKpiScorecardService::LADEN_CHAT_EVAL_TARGET_PCT),
            'lead_conv_target_pct' => (int) round(StaffKpiScorecardService::LADEN_LEAD_CONVERSION_TARGET_PCT),
            'complaint_sla_hours' => StaffKpiScorecardService::LADEN_COMPLAINT_SLA_HOURS,
            'branch_eval_target_pct' => (int) round(StaffKpiScorecardService::BRANCH_STAFF_EVAL_COMPLIANCE_TARGET_PCT),
            'branch_mystery_target_pct' => (int) round(StaffKpiScorecardService::BRANCH_MYSTERY_SHOPPER_TARGET_PCT),
            'branch_stock_target_pct' => (int) round(StaffKpiScorecardService::BRANCH_STOCK_HEALTH_TARGET_PCT),
            'upsell_monthly_target_qar' => (int) StaffSalesAnalytics::DEFAULT_MONTHLY_TARGET,
            'punctuality_target_pct' => (int) round(StaffAttendance::PUNCTUALITY_TARGET_PCT),
            'legal_completion_target_pct' => (int) round(StaffKpiScorecardService::LEGAL_COMPLETION_TARGET_PCT),
            'weekly_branch_audits_target' => StaffKpiScorecardService::SUNDUS_WEEKLY_BRANCH_EVAL_TARGET,
        ];
    }

    /**
     * Authorize a deep-link strictly against the logged-in viewer's real CRM permissions.
     * Isolated portals (`salon_staff`, `legal_team`) can ONLY click links inside their own portal.
     *
     * @param  array<string, mixed>  $params
     * @return array{label: string, url: string, icon: string}|null
     */
    private function authorizeLink(
        User $viewer,
        string $label,
        string $routeName,
        string $gate,
        ?string $module = null,
        array $params = [],
        string $icon = 'bx-link-external'
    ): ?array {
        if (!Route::has($routeName)) {
            return null;
        }

        // Strict portal isolation for Salon Staff & Legal Team (zero unauthorized CRM links)
        if ($viewer->isSalonStaff()) {
            if ($gate !== 'portal_only') {
                return null;
            }

            return [
                'label' => $label,
                'url' => route($routeName, $params),
                'icon' => $icon,
            ];
        }

        if ($viewer->isLegalTeam()) {
            if ($gate !== 'legal_only') {
                return null;
            }

            return [
                'label' => $label,
                'url' => route($routeName, $params),
                'icon' => $icon,
            ];
        }

        $allowed = match ($gate) {
            'super_admin' => $viewer->isSuperAdmin(),
            'admin' => $viewer->isAdmin(),
            'module_view' => $module !== null && ($viewer->isAdmin() || $viewer->canView($module)),
            'module_edit' => $module !== null && ($viewer->isAdmin() || $viewer->canEdit($module)),
            'ops_or_kpi' => $viewer->isAdmin() || $viewer->canView('operations') || $viewer->canView('kpis'),
            'ads' => ($viewer->isAdmin() || $viewer->canView('operations') || $viewer->canView('kpis'))
                && !$viewer->isSocialMediaTeam(),
            'content_hub' => $viewer->isAdmin()
                || $viewer->isOpsLead()
                || $viewer->isSocialMediaTeam()
                || $viewer->canEdit('operations'),
            'finance_ledger' => $viewer->isAdmin() || $viewer->canView('finance') || $viewer->isSalonManager(),
            'monthly_offers' => $viewer->canViewMonthlyOffers(),
            'portal_only' => $viewer->isAdmin()
                || in_array(
                    strtolower(trim((string) $viewer->role)),
                    ['agent', 'salon_manager', 'manager', 'sales_coordinator', 'ops_lead', 'marketing_specialist', 'social_media_editor', 'social_media_agent'],
                    true
                )
                || ($viewer->relationLoaded('staff') ? $viewer->staff !== null : $viewer->staff()->exists()),
            'legal_only' => $viewer->isAdmin() || $viewer->canView('legal_tasks'),
            default => false,
        };

        if (!$allowed) {
            return null;
        }

        return [
            'label' => $label,
            'url' => route($routeName, $params),
            'icon' => $icon,
        ];
    }

    /**
     * Filter out null deep-links cleanly.
     *
     * @param  list<array{label: string, url: string, icon: string}|null>  $links
     * @return list<array{label: string, url: string, icon: string}>
     */
    private function compactLinks(array $links): array
    {
        return array_values(array_filter($links));
    }

    // =========================================================================
    // 1. SOCIAL MEDIA EDITOR (`social_media_editor`)
    // =========================================================================

    private function buildSocialMediaEditorManual(User $viewer, array $t): array
    {
        $videosTarget = $t['monthly_videos_target'];
        $storiesTarget = $t['daily_stories_target'];

        return [
            'mission' => 'Plans, edits, and publishes luxury short-form videos and daily Stories across Instagram, TikTok, and Facebook while keeping Google Drive assets and requested graphic creatives on time (6 days/week · 1 weekly off).',
            'crm_hub' => 'Marketing → Content (Weekly Content Calendar, Graphic Posts, Asset Management) · Services → Monthly Offers',
            'routine' => [
                'daily' => [
                    "Publish {$storiesTarget} Stories every day (7 days/week, pre-scheduled for your weekly off day), update the [[Stories Plan]] text, and tap [[1]]–[[{$storiesTarget}]] in Weekly Content Calendar.",
                    'Edit and post scheduled short-form videos (Reels/TikToks) on time with strong opening hooks, clean captions, balanced lighting & color, and a clear call-to-action to book.',
                    'Paste live Proof URLs to mark posts [[Posted]] (or select [[No Reel (Stories Only)]] on story-only days).',
                    'Collect new raw photos/videos from Old Airport and Al Wakrah, rename them clearly, and sort both Raw and Final files in Google Drive ([[Branch → Month → Raw / Final]]) within 48 hours.',
                ],
                'weekly' => [
                    'Research winning salon trends and hooks, and update the Weekly Content Calendar directly on the CRM (no approval bottleneck) for Instagram, TikTok, and Facebook—keeping all pages aligned with Laleen\'s luxury brand moodboard.',
                    'Verify 0 unfiled or unnamed clips ahead of Friday Google Drive Audits.',
                    'Coordinate with management, Ops Lead, and both branch teams for raw footage, offers, service details, and revisions.',
                ],
                'monthly' => [
                    "Deliver {$videosTarget} edited short-form videos across the month (configurable via Settings) and deliver all requested graphic posts, offer flyers, price cards, story visuals, and paid ad creatives on time with zero errors.",
                ],
            ],
            'workflows' => [
                [
                    'id' => 'sme-calendar',
                    'icon' => 'bx-calendar-edit',
                    'title' => 'Weekly Content Calendar',
                    'crm_path' => 'Marketing → Content → Weekly Content Calendar',
                    'target' => "{$videosTarget} Videos/Mo · {$storiesTarget} Stories/Day",
                    'steps' => [
                        ['title' => 'Plan Directly On The Grid', 'desc' => 'Update your Instagram, TikTok, and Facebook schedule directly on the CRM with no approval bottleneck; select [[No Reel (Stories Only)]] on story-only days.'],
                        ['title' => "Log {$storiesTarget} Daily Stories", 'desc' => "Update the [[Stories Plan]] note and tap [[1]]–[[{$storiesTarget}]] across all 7 days/week (pre-scheduled for your weekly off day)."],
                        ['title' => 'Publish With Proof', 'desc' => 'Post videos with strong opening hooks, clean captions, balanced lighting & color, and a booking CTA, toggle [[IG]] [[TT]] [[FB]], and paste the live proof URL.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Content Calendar ↗', 'kpi.content-calendar.index', 'content_hub', null, [], 'bx-calendar-edit'),
                ],
                [
                    'id' => 'sme-graphics',
                    'icon' => 'bx-palette',
                    'title' => 'Graphic Posts & Paid Ad Creatives',
                    'crm_path' => 'Marketing → Content → Graphic Posts · Services → Monthly Offers',
                    'target' => '100% On-Time · Zero Errors',
                    'steps' => [
                        ['title' => 'Check Requested Briefs', 'desc' => 'Review pending graphic posts, offer flyers, price cards, story visuals, and paid ad creatives along with due times and service details.'],
                        ['title' => 'Verify Moodboard & Prices', 'desc' => 'Keep every design aligned with Laleen\'s approved luxury brand moodboard and double-check QAR prices, branch names, and spelling before export.'],
                        ['title' => 'Upload Clean Finals', 'desc' => 'Deliver completed creatives on time and attach approved visuals inside [[Monthly Offers]] when needed.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Graphic Posts ↗', 'kpi.social-media.content-execution', 'content_hub', null, [], 'bx-palette'),
                ],
                [
                    'id' => 'sme-drive',
                    'icon' => 'bx-folder-open',
                    'title' => 'Asset Management / Google Drive',
                    'crm_path' => 'Marketing → Content → Asset Management',
                    'target' => 'Within 48 Hours · 0 Unfiled Clips',
                    'steps' => [
                        ['title' => 'Collect & Rename Clearly', 'desc' => 'Gather new raw photos and videos from Old Airport and Al Wakrah and rename every file clearly so it can be found in seconds.'],
                        ['title' => 'File Within 48 Hours', 'desc' => 'Upload both raw and edited final clips into Google Drive under [[Branch → Month → Raw / Final]] within 48 hours.'],
                        ['title' => 'Pass Friday Drive Audits', 'desc' => 'Confirm 0 unfiled or unnamed clips ahead of Friday Google Drive Audits and fix any flagged item right away.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Asset Management ↗', 'kpi.social-media.asset-management', 'content_hub', null, [], 'bx-folder-open'),
                ],
            ],
            'kpi' => [
                'headline' => '100-Point Monthly Scorecard',
                'formula_note' => 'All 3 pillars combine to a 0–100 monthly score synced automatically with live CRM Settings.',
                'pillars' => [
                    [
                        'name' => 'Content Plan & Execution',
                        'weight' => "{$t['editor_weight_calendar']}%",
                        'target' => "{$videosTarget} Videos/Mo · {$storiesTarget} Stories/Day · 100% On-Time",
                        'details' => "{$t['editor_weight_videos']} pts Edited Videos ({$videosTarget}/month, tracked daily across the month) + {$t['editor_weight_stories']} pts Daily Stories ({$storiesTarget}/day, 7 days/week, capped at {$storiesTarget}/day) + {$t['editor_weight_on_time']} pts On-Time Plan Execution (No Reel (Stories Only) days excluded from video penalty).",
                    ],
                    [
                        'name' => 'Graphic Posts & Creatives',
                        'weight' => "{$t['editor_weight_graphics']}%",
                        'target' => '100% On-Time & Zero Errors (≥ 85% Pass)',
                        'details' => '100% of requested graphic posts, offer flyers, price cards, story visuals, and paid ad creatives delivered on time with zero errors (≥ 85% pass threshold).',
                    ],
                    [
                        'name' => 'Asset Management',
                        'weight' => "{$t['editor_weight_assets']}%",
                        'target' => 'Within 48 Hours · 0 Unfiled Clips (≥ 85% Pass)',
                        'details' => '100% of raw and final clips renamed and filed in Google Drive (Branch → Month → Raw / Final) within 48 hours with 0 unfiled or unnamed clips on Friday Drive audits (≥ 85% pass threshold).',
                    ],
                ],
                'bands' => [
                    ['range' => '85 – 100', 'label' => 'Target Met', 'tone' => 'emerald'],
                    ['range' => '70 – 84', 'label' => 'Needs Improvement', 'tone' => 'amber'],
                    ['range' => '< 70', 'label' => 'Underperforming', 'tone' => 'rose'],
                ],
            ],
            'rules' => [
                ['type' => 'do', 'text' => 'Keep every video, graphic, and grid post aligned with Laleen\'s approved luxury brand moodboard.'],
                ['type' => 'do', 'text' => 'File and rename all raw and final clips in Google Drive within 48 hours so any file can be found in seconds.'],
                ['type' => 'do', 'text' => "Publish {$storiesTarget} Stories every day (including pre-scheduled Stories on your weekly off day) and paste live proof URLs on time."],
                ['type' => 'dont', 'text' => 'Never publish videos without a clear opening hook, clean captions, and booking CTA, or deliver graphics with pricing/spelling errors.'],
            ],
            'quick_links' => $this->compactLinks([
                $this->authorizeLink($viewer, 'Content Hub', 'marketing.content.index', 'content_hub', null, [], 'bx-palette'),
                $this->authorizeLink($viewer, 'Weekly Calendar', 'kpi.content-calendar.index', 'content_hub', null, [], 'bx-calendar-edit'),
                $this->authorizeLink($viewer, 'Graphic Posts', 'kpi.social-media.content-execution', 'content_hub', null, [], 'bx-image'),
                $this->authorizeLink($viewer, 'Asset Management', 'kpi.social-media.asset-management', 'content_hub', null, [], 'bx-folder-open'),
                $this->authorizeLink($viewer, 'Monthly Offers', 'offers.index', 'monthly_offers', null, [], 'bx-purchase-tag-alt'),
                $this->authorizeLink($viewer, 'Executive KPIs', 'kpi.hub', 'module_view', 'kpis', [], 'bx-line-chart'),
            ]),
        ];
    }

    // =========================================================================
    // 2. SOCIAL MEDIA AGENT (`social_media_agent`)
    // =========================================================================

    private function buildSocialMediaAgentManual(User $viewer, array $t): array
    {
        $infBranch = $t['inf_per_branch_target'];
        $infTotal = $t['inf_total_target'];
        $inboundTargetText = $t['is_baseline_month']
            ? 'Baseline Month Mode (Volume Logged; Remaining Pillars Scale to 100%)'
            : number_format((int) $t['inbound_queries_target']) . ' Qualified Queries / Month (≥ 85%)';

        return [
            'mission' => "Manages Instagram, TikTok, and Facebook DMs/comments within 15 minutes, logs qualified organic leads, and coordinates {$infTotal} local Doha influencer collaborations every month (6 days/week · 1 weekly off).",
            'crm_hub' => 'Marketing → Social Media Management (Influencer Collaborations, DM & Comment Management, Qualified Inbound Queries) · Leads (Organic Social)',
            'routine' => [
                'daily' => [
                    'Reply promptly to all comments and DMs on Instagram, TikTok, and Facebook within 15 minutes during shift hours.',
                    'Direct 100% of price, location, and booking inquiries cleanly to WhatsApp.',
                    'Log every genuine organic inquiry accurately in [[Organic Social Leads]] (Instagram, TikTok, Facebook) for handover to the booking team.',
                    'Update active [[Influencer Collaborations]] statuses and follow up on pending shoot bookings or 72-hour deliverables.',
                ],
                'weekly' => [
                    'Source local Doha female influencers with a real Doha female audience, complete all [[Creator Screening & Shoot Details]] (Brand Fit, Hair Length, Spoken Language, [[Shoot Dress Code]] + [[Confirmed]]), and submit for management approval.',
                    'Coordinate approved influencer visits with Old Airport and Al Wakrah branch managers, verify posting within 72 hours with tracked links/codes, and collect clean video files for Google Drive.',
                    'Review twice-weekly DM & Comment SLA spot-check results and fix any reply speed or routing gaps immediately.',
                ],
                'monthly' => [
                    'Share DM customer feedback and competitor insights with management and Ops Lead during monthly offer planning.',
                    "Hit the monthly Qualified Inbound Queries target and complete {$infTotal} qualified influencer collaborations ({$infBranch} Old Airport + {$infBranch} Al Wakrah).",
                ],
            ],
            'workflows' => [
                [
                    'id' => 'sma-dm-sla',
                    'icon' => 'bx-message-check',
                    'title' => 'DM & Comment Management',
                    'crm_path' => 'Marketing → Social Media Management → DM & Comment Management',
                    'target' => '≤ 15 Min Reply · 100% WhatsApp Routing',
                    'steps' => [
                        ['title' => 'Reply Within 15 Minutes', 'desc' => 'Answer every Instagram, TikTok, and Facebook DM and comment warmly within 15 minutes during shift hours.'],
                        ['title' => 'Route 100% To WhatsApp', 'desc' => 'Direct 100% of price, location, and booking inquiries cleanly to WhatsApp for fast booking handover.'],
                        ['title' => 'Fix Spot-Check Gaps Fast', 'desc' => 'Review management\'s twice-weekly spot checks and correct any reply speed or WhatsApp routing gaps right away.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open DM Management ↗', 'kpi.social-media.dm-management', 'content_hub', null, [], 'bx-message-check'),
                ],
                [
                    'id' => 'sma-inbound',
                    'icon' => 'bx-conversation',
                    'title' => 'Qualified Inbound Queries / Organic Leads',
                    'crm_path' => 'Leads (Organic Social) · Marketing → Social Media Management → Qualified Inbound Queries',
                    'target' => 'Phone-Deduplicated · Live Synced',
                    'steps' => [
                        ['title' => 'Log Genuine Inquiries', 'desc' => 'Record every real organic inquiry under [[Organic Social Leads]] with the exact platform (Instagram, TikTok, or Facebook).'],
                        ['title' => 'Add Clean Phone & Service', 'desc' => 'Save the client\'s exact phone number and service interest so the booking team can follow up smoothly.'],
                        ['title' => 'Sync Monthly Score', 'desc' => 'Phone-deduplicated qualified leads sync automatically into your monthly Qualified Inbound Queries pillar.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Inbound Queries ↗', 'kpi.social-media.inbound-queries', 'content_hub', null, [], 'bx-conversation'),
                ],
                [
                    'id' => 'sma-influencers',
                    'icon' => 'bx-star',
                    'title' => 'Influencer Collaborations + Creator Screening',
                    'crm_path' => 'Marketing → Social Media Management → Influencer Collaborations',
                    'target' => "{$infTotal}/Mo ({$infBranch} Old Airport + {$infBranch} Al Wakrah)",
                    'steps' => [
                        ['title' => 'Complete Creator Screening', 'desc' => 'Verify a real Doha female audience and fill all [[Creator Screening & Shoot Details]] (Brand Fit, Hair Length, Spoken Language, [[Shoot Dress Code]] + [[Confirmed]]).'],
                        ['title' => 'Get Management Approval', 'desc' => 'Wait for management [[Approved]] status before coordinating the salon visit with Old Airport or Al Wakrah branch managers.'],
                        ['title' => 'Verify 72h Post & Clean Video', 'desc' => 'Confirm live posting within 72 hours with tracked links/codes and upload clean video files to Google Drive.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Influencers ↗', 'kpi.social-media.influencers', 'content_hub', null, [], 'bx-star'),
                ],
                [
                    'id' => 'sma-offer-feedback',
                    'icon' => 'bx-bulb',
                    'title' => 'Monthly Offer Feedback & Competitor Insights',
                    'crm_path' => 'Marketing → Social Media Management · Monthly Offer Planning',
                    'target' => 'Monthly Planning Handover',
                    'steps' => [
                        ['title' => 'Track DM Customer Feedback', 'desc' => 'Note repeated pricing questions, requested services, and client objections coming through social DMs and comments.'],
                        ['title' => 'Monitor Doha Competitors', 'desc' => 'Watch trending local salon offers, seasonal packages, and content angles across Doha beauty pages.'],
                        ['title' => 'Share During Monthly Planning', 'desc' => 'Present your DM customer feedback and competitor insights to management and Ops Lead for next month\'s offers.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Social Media Mgmt ↗', 'marketing.social-media-management.index', 'content_hub', null, [], 'bx-group'),
                ],
            ],
            'kpi' => [
                'headline' => '100-Point Monthly Scorecard',
                'formula_note' => 'All 3 pillars combine to a 0–100 monthly score (when Baseline Month Mode is active, remaining pillars scale cleanly to 100%).',
                'pillars' => [
                    [
                        'name' => 'Qualified Inbound Queries',
                        'weight' => "{$t['agent_weight_inbound']}%",
                        'target' => $inboundTargetText,
                        'details' => 'Phone-deduplicated real booking inquiries from Instagram, TikTok, and Facebook logged in CRM vs monthly target (or Baseline Month Mode when active).',
                    ],
                    [
                        'name' => 'Influencer Collaborations',
                        'weight' => "{$t['agent_weight_influencers']}%",
                        'target' => "{$infTotal}/Month ({$infBranch} Old Airport + {$infBranch} Al Wakrah)",
                        'details' => "{$infTotal} approved influencers/month ({$infBranch} Old Airport + {$infBranch} Al Wakrah, strict per-branch cap) with a real Doha female audience, posted within 72 hours using tracked links/codes, and clean video files uploaded to Google Drive.",
                    ],
                    [
                        'name' => 'DM & Comment Management SLA',
                        'weight' => "{$t['agent_weight_dm']}%",
                        'target' => '≤ 15 Min & 100% WhatsApp Routing (≥ 85% Pass)',
                        'details' => 'Twice-weekly spot checks passing both ≤ 15 min reply time during shift hours and 100% WhatsApp routing for price, location, and booking questions (≥ 85% pass threshold).',
                    ],
                ],
                'bands' => [
                    ['range' => '85 – 100', 'label' => 'Target Met', 'tone' => 'emerald'],
                    ['range' => '70 – 84', 'label' => 'Needs Improvement', 'tone' => 'amber'],
                    ['range' => '< 70', 'label' => 'Underperforming', 'tone' => 'rose'],
                ],
            ],
            'rules' => [
                ['type' => 'do', 'text' => 'Reply to every comment and DM within 15 minutes during shift hours and route 100% of booking/price/location questions to WhatsApp.'],
                ['type' => 'do', 'text' => 'Complete all Creator Screening fields and get management approval before confirming any influencer visit with branch managers.'],
                ['type' => 'do', 'text' => 'Verify every influencer posts within 72 hours with a tracked link/code and sends clean video files for Google Drive.'],
                ['type' => 'do', 'text' => 'Share useful DM feedback and competitor insights during monthly offer planning.'],
                ['type' => 'dont', 'text' => 'Never log fake/duplicate leads or confirm an influencer without verifying a real Doha female audience and management approval.'],
            ],
            'quick_links' => $this->compactLinks([
                $this->authorizeLink($viewer, 'Social Media Mgmt Hub', 'marketing.social-media-management.index', 'content_hub', null, [], 'bx-group'),
                $this->authorizeLink($viewer, 'Influencer Collabs', 'kpi.social-media.influencers', 'content_hub', null, [], 'bx-star'),
                $this->authorizeLink($viewer, 'DM & Comment SLA', 'kpi.social-media.dm-management', 'content_hub', null, [], 'bx-message-check'),
                $this->authorizeLink($viewer, 'Inbound Queries', 'kpi.social-media.inbound-queries', 'content_hub', null, [], 'bx-conversation'),
                $this->authorizeLink($viewer, 'Social Leads', 'leads.index', 'module_view', 'leads', [], 'bx-user-plus'),
                $this->authorizeLink($viewer, 'Executive KPIs', 'kpi.hub', 'module_view', 'kpis', [], 'bx-line-chart'),
            ]),
        ];
    }

    // =========================================================================
    // 3. MARKETING SPECIALIST (`marketing_specialist`)
    // =========================================================================

    private function buildMarketingSpecialistManual(User $viewer, array $t): array
    {
        $branchTarget = number_format($t['branch_ad_target_qar']);
        $combinedTarget = number_format($t['combined_ad_target_qar']);
        $convTarget = $t['ad_conversion_target_pct'];

        return [
            'mission' => "Drive {$combinedTarget} QAR/month in attributed Paid Ad revenue ({$branchTarget} QAR per branch) at ≥ {$convTarget}% booking conversion while executing creative testing and ecommerce growth.",
            'crm_hub' => 'Marketing → Ads (Paid Ads Conversion, Monthly Ads Plan) · Leads · Services → Monthly Offers · E-commerce',
            'routine' => [
                'daily' => [
                    'Log new paid ad inquiries with exact normalized phones in Paid Ads Conversion.',
                    'Audit 14-day rolling ad attribution, branch split, and daily ad spend vs booked revenue.',
                    'Review Ecommerce performance metrics (CAC, MER, AOV) and active creative pacing.',
                ],
                'weekly' => [
                    'Update the Monthly Ads Plan — scale winning creatives, rotate fatigued hooks, and kill underperformers.',
                    'Coordinate promo offers and upload approved offer visuals in Monthly Offers when needed.',
                ],
                'monthly' => [
                    'Build next month\'s creative testing roadmap balanced across Old Airport and Al Wakrah.',
                    "Review branch revenue pacing against {$branchTarget} QAR/branch and ≥ {$convTarget}% conversion.",
                ],
            ],
            'workflows' => [
                [
                    'id' => 'mkt-paid-ads',
                    'icon' => 'bx-bullseye',
                    'title' => 'Paid Ads Lead Attribution & ROI',
                    'crm_path' => 'Marketing → Ads → Paid Ads Conversion',
                    'target' => "{$branchTarget} QAR/Branch · ≥ {$convTarget}% Conv",
                    'steps' => [
                        ['title' => 'Log Ad Inquiry Cleanly', 'desc' => 'Click [[+ Add Entry]] with the exact Qatar/international phone so CRM auto-links the customer profile.'],
                        ['title' => 'Sync To Follow-Ups', 'desc' => 'Use [[Send to Follow-Ups]] when chat agents need to chase an unbooked ad inquiry (stays 2-way synced).'],
                        ['title' => 'Track 14-Day Attribution', 'desc' => 'POS checkouts within the 14-day rolling window automatically credit exact branch revenue with zero double counting.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Paid Ads ↗', 'kpi.ads.index', 'ads', null, [], 'bx-bullseye'),
                ],
                [
                    'id' => 'mkt-ads-plan',
                    'icon' => 'bx-layer',
                    'title' => 'Monthly Creative Testing Plan',
                    'crm_path' => 'Marketing → Ads → Monthly Ads Plan',
                    'target' => 'Testing → Scaling Pipeline',
                    'steps' => [
                        ['title' => 'Plan Branch Creatives', 'desc' => 'Add monthly ad concepts tagged by target branch, service focus, and budget allocation.'],
                        ['title' => 'Advance Production Stages', 'desc' => 'Move entries through Planning, Production, and Live Testing without letting ad sets stall.'],
                        ['title' => 'Scale Or Kill Fast', 'desc' => 'Click [[Scale]] on profitable ads and [[Kill]] weak hooks early to protect ROAS.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Monthly Ads Plan ↗', 'kpi.ads-plan.index', 'ads', null, [], 'bx-layer'),
                ],
                [
                    'id' => 'mkt-offers-ecom',
                    'icon' => 'bx-store-alt',
                    'title' => 'Monthly Offers & E-commerce Hub',
                    'crm_path' => 'Services → Monthly Offers · E-commerce',
                    'target' => 'Unified Offers & Unit Economics',
                    'steps' => [
                        ['title' => 'Sync Offer Visuals', 'desc' => 'Upload approved offer graphics inside [[Monthly Offers]] so salon and chat teams share one source.'],
                        ['title' => 'Verify Ecommerce Margins', 'desc' => 'Check PK/QA region isolation, BOM COGS, and daily MER/CAC before increasing ad spend.'],
                        ['title' => 'Close High-Intent Leads', 'desc' => 'Review campaign booking conversion and align offer hooks with high-demand services.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Marketing Ads ↗', 'marketing.ads.index', 'ads', null, [], 'bx-trending-up'),
                ],
            ],
            'kpi' => [
                'headline' => '3 Equal Paid Ads Pillars (33.3% Each on Executive KPIs)',
                'formula_note' => 'All 3 pillars average equally on Executive KPIs (Home Dashboard weights Old Airport Ads 50% and secondary pillars 50%).',
                'pillars' => [
                    [
                        'name' => 'Old Airport Ad Revenue',
                        'weight' => '33.3%',
                        'target' => "{$branchTarget} QAR / Month",
                        'details' => 'Pro-rated MTD from paid POS checkouts attributed to Old Airport ad leads within the 14-day rolling window.',
                    ],
                    [
                        'name' => 'Al Wakrah Ad Revenue',
                        'weight' => '33.3%',
                        'target' => "{$branchTarget} QAR / Month",
                        'details' => "Pro-rated MTD from paid POS checkouts attributed to Al Wakrah ad leads ({$combinedTarget} QAR combined monthly target).",
                    ],
                    [
                        'name' => 'Ad Booking Conversion',
                        'weight' => '33.3%',
                        'target' => "≥ {$convTarget}% Booked",
                        'details' => 'Percentage of period logged ad leads that converted into a booked appointment.',
                    ],
                ],
                'bands' => [
                    ['range' => '≥ 80% / All 3 Pass', 'label' => 'On Track (Emerald)', 'tone' => 'emerald'],
                    ['range' => '50% – 79.9%', 'label' => 'Needs Attention (Amber)', 'tone' => 'amber'],
                    ['range' => '< 50%', 'label' => 'Below Floor (Rose)', 'tone' => 'rose'],
                ],
            ],
            'rules' => [
                ['type' => 'do', 'text' => 'Always record clean 8-digit Qatar or E.164 international phones so POS sales auto-attribute cleanly.'],
                ['type' => 'do', 'text' => 'Balance creative budget across both Old Airport and Al Wakrah — both branches must pass individually.'],
                ['type' => 'dont', 'text' => 'Never log manual revenue overrides — paid POS checkouts sync branch revenue automatically.'],
                ['type' => 'dont', 'text' => 'Never scale an ad set without checking both branch booking conversion and actual POS cash collected.'],
            ],
            'quick_links' => $this->compactLinks([
                $this->authorizeLink($viewer, 'Marketing → Ads', 'marketing.ads.index', 'ads', null, [], 'bx-bullseye'),
                $this->authorizeLink($viewer, 'Paid Ads Conversion', 'kpi.ads.index', 'ads', null, [], 'bx-bar-chart-alt-2'),
                $this->authorizeLink($viewer, 'Monthly Ads Plan', 'kpi.ads-plan.index', 'ads', null, [], 'bx-layer'),
                $this->authorizeLink($viewer, 'Monthly Offers', 'offers.index', 'monthly_offers', null, [], 'bx-purchase-tag-alt'),
                $this->authorizeLink($viewer, 'E-commerce Hub', 'ecommerce.index', 'module_view', 'ecommerce', [], 'bx-store-alt'),
                $this->authorizeLink($viewer, 'Executive KPIs', 'kpi.hub', 'module_view', 'kpis', [], 'bx-line-chart'),
            ]),
        ];
    }

    // =========================================================================
    // 4. CHAT AGENT (`agent`)
    // =========================================================================

    private function buildChatAgentManual(User $viewer, array $t): array
    {
        $dailyQuota = $t['chat_agent_daily_quota'];
        $chatQa = number_format((float) $t['chat_qa_target_pct'], 1) . '%';

        return [
            'mission' => 'Turns WhatsApp and chat inquiries into confirmed salon bookings while keeping CRM leads, follow-ups, and shift handovers accurate (7.5 hours/day · 6 days/week · 1 weekly off).',
            'crm_hub' => 'Leads · Bookings / Enhanced Calendar · Clients · Services & Monthly Offers · My Profile',
            'routine' => [
                'daily' => [
                    'Complete your daily shift check-in on time and review handover notes from the previous shift.',
                    'Reply warmly and quickly (under 5 minutes) to customer inquiries across WhatsApp and assigned chat channels.',
                    'Share accurate details on salon services, combos, products, pricing, and active monthly offers, and guide clients smoothly into confirmed appointments.',
                    'Work today\'s follow-up leads first in [[Leads]], and proactively follow up on open inquiries, cancelled bookings, no-shows, and active promotions.',
                    'Log and update every lead, client profile, booking, follow-up date, and status accurately in the CRM (always assigning yourself as [[Booking Agent]]).',
                    'Check live calendar availability closely with branch managers and reception, and escalate complex service consultations, scheduling conflicts, or complaints immediately.',
                    'Leave clear shift handover notes for the next chat agent before signing off.',
                ],
                'weekly' => [
                    'Review feedback from management\'s Chat QA evaluations and coaching from the Sales Coordinator, and apply corrections immediately in live chats.',
                    'Double-check pending leads and open follow-ups so nothing slips overdue.',
                ],
                'monthly' => [
                    'Review updated [[Monthly Offers]], combos, services, and Service Steps so every recommendation and price quoted is 100% accurate.',
                ],
            ],
            'workflows' => [
                [
                    'id' => 'agt-leads',
                    'icon' => 'bx-conversation',
                    'title' => 'Leads & Daily Follow-Ups',
                    'crm_path' => 'Leads',
                    'target' => '< 5 Min Reply · Zero Overdue',
                    'steps' => [
                        ['title' => 'Work Today\'s Follow-Ups First', 'desc' => 'Open [[Leads]] (defaults to today\'s follow-up date), reply promptly, and clear open inquiries before anything goes overdue.'],
                        ['title' => 'Follow Up Proactively', 'desc' => 'Reach back out to pending inquiries, cancelled bookings, no-shows, and active promo leads until booked or clearly closed.'],
                        ['title' => 'Keep Lead Statuses Clean', 'desc' => 'Update every lead status and next follow-up date accurately in the CRM after each conversation.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Leads ↗', 'leads.index', 'module_view', 'leads', [], 'bx-user-plus'),
                ],
                [
                    'id' => 'agt-booking-quota',
                    'icon' => 'bx-calendar-check',
                    'title' => 'Booking & Live Availability',
                    'crm_path' => 'Bookings / Calendar · Clients',
                    'target' => "{$dailyQuota} Confirmed Bookings/Day",
                    'steps' => [
                        ['title' => 'Check Live Branch Slots', 'desc' => 'Verify live calendar availability closely with branch managers and reception before confirming any slot.'],
                        ['title' => 'Update Client Profile', 'desc' => 'Create or update the [[Clients]] profile cleanly with accurate phone numbers, notes, and service preferences.'],
                        ['title' => 'Book & Assign Yourself', 'desc' => 'Book confirmed clients directly into [[Calendar]] and always set your own name as [[Booking Agent]].'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Calendar ↗', 'appointments.calendar', 'module_view', 'calendar', [], 'bx-calendar-check'),
                ],
                [
                    'id' => 'agt-services-escalations',
                    'icon' => 'bx-briefcase',
                    'title' => 'Services, Offers & Escalations',
                    'crm_path' => 'Services · Monthly Offers',
                    'target' => '100% Accurate Quotes & Fast Escalation',
                    'steps' => [
                        ['title' => 'Check Services & Steps', 'desc' => 'Use [[Services]] (including Service Steps) and [[Monthly Offers]] to give accurate combo, product, and pricing answers.'],
                        ['title' => 'Guide To Confirmation', 'desc' => 'Recommend the best matching service or combo clearly and confirm branch, date, and time in writing.'],
                        ['title' => 'Escalate Immediately', 'desc' => 'Escalate complex service consultations, scheduling conflicts, or complaints right away to branch management or the Sales Coordinator.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Services ↗', 'services.index', 'module_view', 'services', [], 'bx-briefcase'),
                ],
            ],
            'kpi' => [
                'headline' => "{$dailyQuota} Confirmed Bookings/Day & Chat Quality",
                'formula_note' => 'Bookings are tracked daily across the month by creation date (12 AM–12 AM Qatar time), max 1 per client per day.',
                'pillars' => [
                    [
                        'name' => 'Daily & Monthly Confirmed Bookings',
                        'weight' => 'Primary Quota',
                        'target' => "{$dailyQuota} confirmed bookings/day",
                        'details' => "Tracked daily across the month by creation date (12 AM–12 AM Qatar time, 1 per client/day) with your name set as Booking Agent. Important: cancelled, soft-deleted, and Salon Staff bookings do not count.",
                    ],
                    [
                        'name' => 'Chat Quality & Response Speed',
                        'weight' => 'Management QA',
                        'target' => "≥ {$chatQa} Average",
                        'details' => "Average score on management's 15-point Chat QA evaluations (< 5 min reply speed, warm tone, and accurate service/combo/offer recommendations).",
                    ],
                    [
                        'name' => 'Follow-Up & Shift Discipline',
                        'weight' => 'Daily Standard',
                        'target' => 'On-Time Check-Ins & Handovers',
                        'details' => 'Consistent daily shift check-ins, clean shift handovers, accurate CRM lead updates, and timely follow-up on pending leads, no-shows, and promotions.',
                    ],
                ],
                'bands' => [
                    ['range' => '≥ 85% / Quota Met', 'label' => 'On Target (Emerald)', 'tone' => 'emerald'],
                    ['range' => '50% – 84.9%', 'label' => 'At Risk (Amber)', 'tone' => 'amber'],
                    ['range' => '< 50%', 'label' => 'Off Track (Rose)', 'tone' => 'rose'],
                ],
            ],
            'rules' => [
                ['type' => 'do', 'text' => 'Clock in on time, check live calendar availability with branch teams, and leave clean handover notes every shift.'],
                ['type' => 'do', 'text' => 'Always assign yourself as [[Booking Agent]] and keep every lead, client profile, and follow-up date updated in the CRM.'],
                ['type' => 'do', 'text' => 'Follow up proactively on pending leads, cancelled bookings, and no-shows.'],
                ['type' => 'do', 'text' => 'Escalate complex consultations, scheduling conflicts, or client complaints promptly to branch management.'],
                ['type' => 'dont', 'text' => 'Never quote outdated prices/offers, leave overdue leads unattended, or book without checking live branch availability.'],
            ],
            'quick_links' => $this->compactLinks([
                $this->authorizeLink($viewer, 'Leads Queue', 'leads.index', 'module_view', 'leads', [], 'bx-user-plus'),
                $this->authorizeLink($viewer, 'Enhanced Calendar', 'appointments.calendar', 'module_view', 'calendar', [], 'bx-calendar-check'),
                $this->authorizeLink($viewer, 'Client Directory', 'customers.index', 'module_view', 'clients', [], 'bx-id-card'),
                $this->authorizeLink($viewer, 'Services & Steps', 'services.index', 'module_view', 'services', [], 'bx-briefcase'),
                $this->authorizeLink($viewer, 'Monthly Offers', 'offers.index', 'monthly_offers', null, [], 'bx-purchase-tag-alt'),
                $this->authorizeLink($viewer, 'My Profile', 'portal.profile', 'portal_only', null, ['tab' => 'performance'], 'bx-user'),
            ]),
        ];
    }

    // =========================================================================
    // 5. SALES COORDINATOR (`sales_coordinator`)
    // =========================================================================

    private function buildSalesCoordinatorManual(User $viewer, array $t): array
    {
        $teamQuota = $t['sales_team_daily_quota'];
        $chatQa = $t['chat_qa_target_pct'];
        $leadConv = $t['lead_conv_target_pct'];
        $slaHours = $t['complaint_sla_hours'];

        $monthlyTeamQuota = $teamQuota * 30;

        return [
            'mission' => 'Leads daily chat sales, agent coaching, lead follow-ups, marketing coordination, and weekend live chat shifts (6 days/week · Monday weekly off).',
            'crm_hub' => 'Leads · Bookings / Enhanced Calendar · Clients · KPIs · Marketing → Ads · Operations (Complaints) · Services',
            'routine' => [
                'daily' => [
                    "Track the chat team's daily pace toward {$teamQuota} bookings/day across all active Chat Agents.",
                    'Assign all new leads quickly and clear overdue follow-ups every day.',
                    'Check live agent chats, help agents fix booking issues, and keep CRM records accurate (Daily Bookings, Appointment Calendar, Leads & Follow-Ups, Ads Lists, Client Complaints, and Agent Daily Target Reports).',
                    "Check Google Reviews and resolve customer complaints across both branches within {$slaHours} hours.",
                ],
                'weekly' => [
                    'Cover live customer chat shifts on Saturday Evening (4:30 PM – 12:00 AM PKT) and Sunday Morning (9:00 AM – 4:30 PM PKT).',
                    'Review management\'s completed 15-point Chat QA evaluations, coach agents on every mistake found, and make sure corrections are applied in live chats.',
                    'Meet with the Marketing Specialist to review ad lead quality, ad performance, new offer ideas, and booking results.',
                    'Report any CRM bugs or needed improvements to management.',
                ],
                'monthly' => [
                    'Hold agent performance reviews and keep CRM Services and Salon Staff lists up to date.',
                    'Manage hiring, onboarding, and full CRM/sales training whenever a replacement chat agent is needed (with management approval).',
                ],
            ],
            'workflows' => [
                [
                    'id' => 'sc-team-pacing',
                    'icon' => 'bx-line-chart',
                    'title' => 'Daily Bookings & Clean Lead Tracking',
                    'crm_path' => 'Leads · Bookings / Enhanced Calendar · KPIs → Agent Target Reports',
                    'target' => "{$teamQuota} Bookings/Day · ≥ {$leadConv}% Conv",
                    'steps' => [
                        ['title' => 'Assign New Leads Fast', 'desc' => 'Assign new inquiries immediately in [[Leads]] and clear [[Overdue Follow-ups]] every day.'],
                        ['title' => 'Track Daily Team Pace', 'desc' => 'Check each agent\'s bookings inside [[Agent Target Reports]] and [[KPIs]] to stay on daily pace.'],
                        ['title' => 'Keep CRM Records Accurate', 'desc' => 'Check Daily Bookings, Appointment Calendar, Ads Lists, and [[Booking Agent]] names so records stay clean.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Leads ↗', 'leads.index', 'module_view', 'leads', [], 'bx-user-plus'),
                ],
                [
                    'id' => 'sc-chat-qa-backup',
                    'icon' => 'bx-award',
                    'title' => 'Chat Coaching & Weekend Backup Shifts',
                    'crm_path' => 'KPIs → Chat Evaluations · Enhanced Calendar',
                    'target' => "≥ {$chatQa}.0% Chat QA · Sat/Sun Shifts",
                    'steps' => [
                        ['title' => 'Review Management QA', 'desc' => 'Open [[KPIs]] to review completed 15-point [[Chat Evaluations]] graded and logged by management.'],
                        ['title' => 'Coach & Apply Fixes', 'desc' => 'Coach each agent on every missed point and verify the corrections are applied in live chats.'],
                        ['title' => 'Cover Weekend Live Shifts', 'desc' => 'Handle live chats and bookings on [[Sat 4:30 PM–12:00 AM PKT]] and [[Sun 9:00 AM–4:30 PM PKT]].'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Chat QA ↗', 'kpi.chat-eval.index', 'ops_or_kpi', null, [], 'bx-message-check'),
                ],
                [
                    'id' => 'sc-marketing-ads',
                    'icon' => 'bx-bullseye',
                    'title' => 'Marketing & Paid Ads Coordination',
                    'crm_path' => 'Marketing → Ads · Leads',
                    'target' => 'Ad Lead Quality & Booking Growth',
                    'steps' => [
                        ['title' => 'Review Ad Lead Quality', 'desc' => 'Check ad performance, incoming lead quality, and booking results closely with the Marketing Specialist.'],
                        ['title' => 'Share Offer & Ad Ideas', 'desc' => 'Pass common client questions and popular services to Marketing for stronger campaign updates and offers.'],
                        ['title' => 'Grow Confirmed Bookings', 'desc' => 'Match chat follow-up replies with live ads so more ad inquiries turn into confirmed visits.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Paid Ads ↗', 'kpi.ads.index', 'ads', null, [], 'bx-bullseye'),
                ],
                [
                    'id' => 'sc-complaints-readiness',
                    'icon' => 'bx-shield-quarter',
                    'title' => 'Complaints, Google Reviews & Hiring',
                    'crm_path' => 'Operations → Complaints · Services · Staff Management',
                    'target' => "≤ {$slaHours}h Resolution · Ready Team",
                    'steps' => [
                        ['title' => "Close Complaints In {$slaHours}h", 'desc' => 'Resolve customer complaints across both branches within 48 hours so nothing carries over open.'],
                        ['title' => 'Address Google Reviews', 'desc' => 'Check Google Reviews daily and work with branch managers to resolve negative reviews quickly.'],
                        ['title' => 'Keep CRM & Team Ready', 'desc' => 'Report CRM bugs or needed updates, and recruit, onboard, and train replacement chat agents whenever needed.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Complaints ↗', 'staffs.index', 'module_view', 'staff', ['tab' => 'complaints'], 'bx-error-circle'),
                ],
            ],
            'kpi' => [
                'headline' => '4 Equal Pillars (25% Each)',
                'formula_note' => 'All 4 pillars carry equal 25% weight in Executive KPIs; passing requires hitting every target.',
                'pillars' => [
                    [
                        'name' => 'Team Daily Booking Target',
                        'weight' => '25%',
                        'target' => "{$teamQuota} / Day ({$monthlyTeamQuota} per 30-Day Month)",
                        'details' => "{$teamQuota} bookings/day combined across all Chat Agents ({$monthlyTeamQuota} per 30-day month, tracked daily across the month; cancelled, soft-deleted, and Salon Staff bookings excluded).",
                    ],
                    [
                        'name' => 'Agent Chat Quality',
                        'weight' => '25%',
                        'target' => "≥ {$chatQa}.0% Team Average",
                        'details' => "≥ {$chatQa}.0% average team score on management's 15-point Chat QA evaluations. Management grades the chats; the Sales Coordinator coaches agents and makes sure mistakes are fixed.",
                    ],
                    [
                        'name' => 'Lead Conversion & Clean Follow-Ups',
                        'weight' => '25%',
                        'target' => "≥ {$leadConv}.0% Booked · No Backlog",
                        'details' => "≥ {$leadConv}.0% of CRM leads converted into bookings, with all new leads assigned quickly and no backlog of overdue follow-ups.",
                    ],
                    [
                        'name' => 'Complaint Resolution Speed',
                        'weight' => '25%',
                        'target' => "100% Within {$slaHours} Hours",
                        'details' => "100% of complaints resolved within {$slaHours} hours (including open complaints carried over from the previous month), paired with quick follow-up on negative Google Reviews.",
                    ],
                ],
                'standards_note' => 'Core Operational Standards: Strong personal booking conversion, fast replies, and accurate bookings during Saturday/Sunday backup shifts; timely hiring and training of replacement agents; active coordination with Marketing and CRM updates.',
                'bands' => [
                    ['range' => '≥ 80% / 4 of 4 Pass', 'label' => 'On Track (Emerald)', 'tone' => 'emerald'],
                    ['range' => '50% – 79.9%', 'label' => 'Needs Attention (Amber)', 'tone' => 'amber'],
                    ['range' => '< 50%', 'label' => 'Below Target (Rose)', 'tone' => 'rose'],
                ],
            ],
            'rules' => [
                ['type' => 'do', 'text' => 'Assign every new lead quickly and clear overdue follow-ups every day.'],
                ['type' => 'do', 'text' => 'Act immediately on every management Chat QA evaluation — coach the agent, fix the mistake, and stop it from happening again.'],
                ['type' => 'do', 'text' => 'Cover Saturday Evening (4:30 PM – 12:00 AM PKT) and Sunday Morning (9:00 AM – 4:30 PM PKT) live chat shifts with fast, accurate bookings.'],
                ['type' => 'do', 'text' => 'Stay closely aligned with Marketing on ad results and with branch managers on Google Review recovery.'],
                ['type' => 'dont', 'text' => 'Never let complaints pass 48 hours or leave shift gaps when replacing a chat agent.'],
            ],
            'quick_links' => $this->compactLinks([
                $this->authorizeLink($viewer, 'Leads Queue', 'leads.index', 'module_view', 'leads', [], 'bx-user-plus'),
                $this->authorizeLink($viewer, 'Enhanced Calendar', 'appointments.calendar', 'module_view', 'calendar', [], 'bx-calendar-check'),
                $this->authorizeLink($viewer, 'Agent Targets', 'kpi.agents.index', 'ops_or_kpi', null, [], 'bx-line-chart'),
                $this->authorizeLink($viewer, 'Chat QA Audits', 'kpi.chat-eval.index', 'ops_or_kpi', null, [], 'bx-message-check'),
                $this->authorizeLink($viewer, 'Paid Ads', 'kpi.ads.index', 'ads', null, [], 'bx-bullseye'),
                $this->authorizeLink($viewer, 'Complaints', 'staffs.index', 'module_view', 'staff', ['tab' => 'complaints'], 'bx-shield-quarter'),
                $this->authorizeLink($viewer, 'Services & Steps', 'services.index', 'module_view', 'services', [], 'bx-briefcase'),
                $this->authorizeLink($viewer, 'Executive KPIs', 'kpi.hub', 'module_view', 'kpis', [], 'bx-bar-chart-alt-2'),
            ]),
        ];
    }

    // =========================================================================
    // 6. SALON MANAGER (`salon_manager`)
    // =========================================================================

    private function buildSalonManagerManual(User $viewer, array $t): array
    {
        $evalTarget = $t['branch_eval_target_pct'];
        $mysteryTarget = $t['branch_mystery_target_pct'];
        $stockTarget = $t['branch_stock_target_pct'];
        $slaHours = $t['complaint_sla_hours'];
        $upsellTarget = number_format($t['upsell_monthly_target_qar']);

        return [
            'mission' => 'Run 5-star branch operations, coach stylists on chair upsells, complete Mon–Tue evaluations, maintain ≥ 85% stock health, submit Blind EOD Close, and keep branch complaints at 0 open.',
            'crm_hub' => 'Bookings / Calendar · Clients · Staff (Attendance, Leave, Evaluations) · Stock · Finance → Sales Ledger (Blind EOD Close) · Operations (Complaints) · Services',
            'routine' => [
                'daily' => [
                    'Log stylist check-in attendance accurately at shift start and check allergy alerts on today\'s visits.',
                    'Coach chair-side upsells & retail add-ons (log via [[+ Add upsell]] credited to performing stylist).',
                    'Review any open branch complaints and submit [[Blind EOD Close]] inside Finance → Sales Ledger at closing.',
                ],
                'weekly' => [
                    'Complete Monday Staff Evaluations for 100% of active branch staff during the Mon–Tue Doha window (locks Wed 00:00).',
                    'Submit weekly Branch Stock counts against par levels so low/out-of-stock items are restocked early.',
                    'Review Service Steps and Monthly Offers with your floor team during morning huddles.',
                ],
                'monthly' => [
                    "Keep Mystery Shopper average ≥ {$mysteryTarget}%, Stock Health ≥ {$stockTarget}%, and chair upsells on {$upsellTarget} QAR/staff pace.",
                    'Verify all leave requests and overtime entries are clean before payroll close.',
                ],
            ],
            'workflows' => [
                [
                    'id' => 'sm-floor-eod',
                    'icon' => 'bx-credit-card-front',
                    'title' => 'Floor Bookings, Combos & Blind EOD Close',
                    'crm_path' => 'Enhanced Calendar · Finance → Sales Ledger (Blind EOD Close)',
                    'target' => 'Daily Exact Closing',
                    'steps' => [
                        ['title' => 'Manage Live Floor & Combos', 'desc' => 'Check in clients on [[Enhanced Calendar]], redeem active [[Combo Packages]] at 0.00 QAR, and log chair upsells.'],
                        ['title' => 'Verify Split Tenders', 'desc' => 'Ensure every paid ticket balances exact Cash, Card, and Online amounts before the client leaves.'],
                        ['title' => 'Submit Blind EOD Close', 'desc' => 'At closing, open [[Finance → Sales Ledger]], count physical cash/card terminals blindly, and submit EOD Close.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Sales Ledger ↗', 'appointments.revenue.index', 'finance_ledger', null, ['tab' => 'sales-ledger'], 'bx-money'),
                ],
                [
                    'id' => 'sm-mon-evals',
                    'icon' => 'bx-user-check',
                    'title' => 'Monday Staff Evaluations (Mon–Tue Window)',
                    'crm_path' => 'Operations → Salon Staff Evaluations',
                    'target' => "{$evalTarget}% Roster · Locks Wed 00:00",
                    'steps' => [
                        ['title' => 'Open On Mon Or Tue', 'desc' => 'Click [[+ New Evaluation]] during the open Monday–Tuesday Doha window.'],
                        ['title' => 'Grade 100% Of Branch Roster', 'desc' => 'Score every active branch stylist 1–5 across quality, punctuality, and hospitality (note leave/sick context).'],
                        ['title' => 'Verify Fully Evaluated', 'desc' => 'Confirm your branch banner reads [[Fully Evaluated]] before Wednesday 00:00 lock.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Evaluations ↗', 'kpi.evaluations.index', 'ops_or_kpi', null, [], 'bx-user-check'),
                ],
                [
                    'id' => 'sm-stock-complaints',
                    'icon' => 'bx-box',
                    'title' => 'Branch Stock Health & 48h Complaints',
                    'crm_path' => 'Stock · Staff Management → Complaints',
                    'target' => "≥ {$stockTarget}% Stock · 0 Open Complaints",
                    'steps' => [
                        ['title' => 'Update Weekly Stock Sheet', 'desc' => 'Open [[Stock]] for your branch, count closing quantities against par levels, and flag shortages early.'],
                        ['title' => 'Log Branch Complaints Same Day', 'desc' => 'Record any service issue under [[Complaints]] with involved staff, service, and factual notes.'],
                        ['title' => 'Resolve Within 48 Hours', 'desc' => 'Complete client redo/recovery and mark [[Resolved]] so open branch complaints return to 0.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Branch Stock ↗', 'stock.index', 'module_view', 'stock', [], 'bx-box'),
                ],
            ],
            'kpi' => [
                'headline' => '4 Equal Branch Pillars (25% Each; 33.3% If Stock Unconfigured)',
                'formula_note' => 'All branch pillars are strictly isolated to your assigned branch (Old Airport or Al Wakrah).',
                'pillars' => [
                    [
                        'name' => 'Monday Staff Evaluation Compliance',
                        'weight' => '25%',
                        'target' => "{$evalTarget}% Roster (Mon–Tue)",
                        'details' => 'All active branch stylists evaluated before Wednesday 00:00 Doha lock (grace window active on Mon–Tue).',
                    ],
                    [
                        'name' => 'Branch Mystery Shopper Score',
                        'weight' => '25%',
                        'target' => "≥ {$mysteryTarget}% Average",
                        'details' => 'Average score across official Admin branch audits for your branch (0 audits in a month scores 0%).',
                    ],
                    [
                        'name' => 'Branch Complaints SLA',
                        'weight' => '25%',
                        'target' => "≤ {$slaHours}h & 0 Open",
                        'details' => 'Branch-scoped complaints resolved within 48h AND 0 open tickets (including prior-month carry-overs).',
                    ],
                    [
                        'name' => 'Branch Stock Health',
                        'weight' => '25% (when items configured)',
                        'target' => "≥ {$stockTarget}% Above Par",
                        'details' => 'Percentage of active branch stock items at or above configured par level (Home Dashboard also tracks Chair Upsells at ' . $upsellTarget . ' QAR/staff/mo).',
                    ],
                ],
                'bands' => [
                    ['range' => '≥ 80% / All Pass', 'label' => 'On Track (Emerald)', 'tone' => 'emerald'],
                    ['range' => '50% – 79.9%', 'label' => 'At Risk (Amber — Open Complaints Block Green)', 'tone' => 'amber'],
                    ['range' => '< 50%', 'label' => 'Below Floor (Rose)', 'tone' => 'rose'],
                ],
            ],
            'rules' => [
                ['type' => 'do', 'text' => 'Always click [[Cancel]] (never delete) on cancelled Combo visits so unused package slots restore cleanly.'],
                ['type' => 'do', 'text' => 'Submit [[Blind EOD Close]] every evening and keep [[Service Steps]] updated when protocols change.'],
                ['type' => 'dont', 'text' => 'Never miss the Mon–Tue evaluation cutoff — backdating is blocked after Wednesday 00:00 Doha time.'],
                ['type' => 'dont', 'text' => 'Never leave a branch complaint open — even 1 open branch ticket prevents an On Target status.'],
            ],
            'quick_links' => $this->compactLinks([
                $this->authorizeLink($viewer, 'Enhanced Calendar', 'appointments.calendar', 'module_view', 'calendar', [], 'bx-calendar-check'),
                $this->authorizeLink($viewer, 'Sales Ledger & EOD', 'appointments.revenue.index', 'finance_ledger', null, ['tab' => 'sales-ledger'], 'bx-money'),
                $this->authorizeLink($viewer, 'Staff Evaluations', 'kpi.evaluations.index', 'ops_or_kpi', null, [], 'bx-user-check'),
                $this->authorizeLink($viewer, 'Branch Stock', 'stock.index', 'module_view', 'stock', [], 'bx-box'),
                $this->authorizeLink($viewer, 'Complaints', 'staffs.index', 'module_view', 'staff', ['tab' => 'complaints'], 'bx-shield-quarter'),
                $this->authorizeLink($viewer, 'Staff Sales', 'kpi.staff-sales.index', 'ops_or_kpi', null, [], 'bx-line-chart'),
            ]),
        ];
    }

    // =========================================================================
    // 7. OPS LEAD (`ops_lead`)
    // =========================================================================

    private function buildOpsLeadManual(User $viewer, array $t): array
    {
        return [
            'mission' => 'Keep all 4 remote teams hitting 100% of their KPI targets while enforcing Drive audits, DM spot checks, Ops Tracker deadlines, Stock, and Legal coordination.',
            'crm_hub' => 'KPIs · Operations (Ops Action Tracker, Complaints) · Marketing (Content, Social Media Management, Ads) · Staff · Stock · Legal Tasks',
            'routine' => [
                'daily' => [
                    'Open Executive KPIs → Ops Lead scorecard and follow up immediately on any red/amber remote team.',
                    'Review Ops Action Tracker overdue items, open complaints, and cross-team blockers.',
                    'Verify Social Media Editor daily story tracking and Paid Ads / Booking desk daily pace.',
                ],
                'weekly' => [
                    'Conduct and log twice-weekly DM & Comment Spot Checks (≤ 15 min reply + 100% WhatsApp routing).',
                    'Conduct and log Friday Drive Audits (0 unfiled clips + 48h filing SLA) in Asset Management.',
                    'Audit branch weekly Stock submissions and Legal Tasks approaching deadlines.',
                ],
                'monthly' => [
                    'Update Social Media KPI Settings when monthly targets or probation/baseline stages change.',
                    'Use Role Manuals in CRM Guides to onboard new hires and standardize handoffs.',
                ],
            ],
            'workflows' => [
                [
                    'id' => 'ops-remote-oversight',
                    'icon' => 'bx-radar',
                    'title' => '4-Team Remote KPI Governance',
                    'crm_path' => 'KPIs → Executive KPI Dashboard',
                    'target' => '4 / 4 Remote Teams Passing',
                    'steps' => [
                        ['title' => 'Inspect Live Gaps', 'desc' => 'Review the auto-synced gap callout on each of your 4 remote teams inside [[KPIs]].'],
                        ['title' => 'Intervene Early', 'desc' => 'Assign concrete corrective tasks in [[Ops Action Tracker]] whenever any pillar drops below pace.'],
                        ['title' => 'Verify Closure', 'desc' => 'Re-check the live scorecard after intervention until all 4 teams show [[Passing]].'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Executive KPIs ↗', 'kpi.hub', 'module_view', 'kpis', [], 'bx-line-chart'),
                ],
                [
                    'id' => 'ops-sm-audits',
                    'icon' => 'bx-check-double',
                    'title' => 'DM Spot Checks & Friday Drive Audits',
                    'crm_path' => 'Marketing → Social Media Management (DM Checks) · Marketing → Content (Asset Management)',
                    'target' => '2× Weekly DM · Weekly Friday Drive',
                    'steps' => [
                        ['title' => 'Run Twice-Weekly DM Checks', 'desc' => 'Sample IG, TikTok & FB inboxes and log pass/fail for ≤ 15 min reply and 100% WhatsApp routing.'],
                        ['title' => 'Run Friday Drive Audits', 'desc' => 'Inspect Branch → Month folders in Drive and log unfiled clip count + 48h SLA compliance.'],
                        ['title' => 'Coach & Calibrate Targets', 'desc' => 'Adjust monthly content/inbound targets inside Marketing [[Settings]] when approved by Admin.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Marketing Hub ↗', 'kpi.marketing.index', 'ops_or_kpi', null, [], 'bx-bullseye'),
                ],
                [
                    'id' => 'ops-tracker-stock-legal',
                    'icon' => 'bx-task',
                    'title' => 'Ops Action Tracker, Stock & Legal Coordination',
                    'crm_path' => 'Staff Management → Ops Action Tracker · Stock · Legal Tasks',
                    'target' => 'Zero Overdue Blockers',
                    'steps' => [
                        ['title' => 'Track Weekly Actions', 'desc' => 'Assign owners and due dates in [[Ops Action Tracker]]; unfinished tasks roll over cleanly each week.'],
                        ['title' => 'Monitor Branch Stock', 'desc' => 'Verify Old Airport and Al Wakrah stock sheets stay above 85% par health and approve restocks.'],
                        ['title' => 'Clear Legal Bottlenecks', 'desc' => 'Coordinate documents between branches and [[Legal Tasks]] so renewals never slip past deadlines.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Ops Tracker ↗', 'staff.ops-tracker.index', 'module_view', 'staff', [], 'bx-task'),
                ],
            ],
            'kpi' => [
                'headline' => 'Remote Teams Attainment (Strict 100% Pass Rule)',
                'formula_note' => 'Auto-synced directly from all 4 live remote team scorecards. Ops Lead earns Target Met ONLY when 4 / 4 teams pass.',
                'pillars' => [
                    [
                        'name' => '1. Marketing & Ads Lead',
                        'weight' => '25% (1 of 4 Teams)',
                        'target' => '3 / 3 Ads KPIs Passing',
                        'details' => 'Old Airport & Al Wakrah Ad Revenue (15,000 QAR/branch) + ≥ 20% Ad Booking Conversion.',
                    ],
                    [
                        'name' => '2. Customer Service & Sales Lead',
                        'weight' => '25% (1 of 4 Teams)',
                        'target' => '4 / 4 CS & Sales KPIs Passing',
                        'details' => '26/day Team Bookings + ≥ 85% Chat QA + ≥ 30% Lead Conversion + 100% ≤ 48h Complaint SLA.',
                    ],
                    [
                        'name' => '3. Social Media Editor',
                        'weight' => '25% (1 of 4 Teams)',
                        'target' => '≥ 85 / 100 (Target Met)',
                        'details' => '45% Content Calendar (25 videos/mo + 4 stories/day + on-time) + 35% Graphics + 20% Drive Audits.',
                    ],
                    [
                        'name' => '4. Social Media Agent',
                        'weight' => '25% (1 of 4 Teams)',
                        'target' => '≥ 85 / 100 (Target Met)',
                        'details' => '45% Qualified Inbound Queries + 30% Influencers (2+2 branch capped) + 25% DM Spot Checks.',
                    ],
                ],
                'bands' => [
                    ['range' => '4 / 4 Passing (100%)', 'label' => 'Target Met (Emerald)', 'tone' => 'emerald'],
                    ['range' => '2–3 / 4 Passing (50–75%)', 'label' => 'Action Required (Amber)', 'tone' => 'amber'],
                    ['range' => '0–1 / 4 Passing (< 50%)', 'label' => 'Action Required (Rose)', 'tone' => 'rose'],
                ],
            ],
            'rules' => [
                ['type' => 'do', 'text' => 'Log Friday Drive Audits and twice-weekly DM Spot Checks consistently so Social Media scorecards stay live.'],
                ['type' => 'do', 'text' => 'Use this Role Manuals page to train new staff and align cross-department handoffs.'],
                ['type' => 'dont', 'text' => 'Never approve Influencer Collaborations on Admin\'s behalf — brief approvals remain Admin-only.'],
                ['type' => 'dont', 'text' => 'Never wait until month-end to escalate an underperforming remote team — 1 failing team fails the Ops Lead target.'],
            ],
            'quick_links' => $this->compactLinks([
                $this->authorizeLink($viewer, 'Executive KPIs', 'kpi.hub', 'module_view', 'kpis', [], 'bx-line-chart'),
                $this->authorizeLink($viewer, 'Marketing Hub', 'kpi.marketing.index', 'ops_or_kpi', null, [], 'bx-bullseye'),
                $this->authorizeLink($viewer, 'Ops Action Tracker', 'staff.ops-tracker.index', 'module_view', 'staff', [], 'bx-task'),
                $this->authorizeLink($viewer, 'Branch Stock', 'stock.index', 'module_view', 'stock', [], 'bx-box'),
                $this->authorizeLink($viewer, 'Legal Tasks', 'legal.tasks.index', 'legal_only', null, [], 'bx-check-shield'),
                $this->authorizeLink($viewer, 'Staff Directory', 'staffs.index', 'module_view', 'staff', [], 'bx-user'),
            ]),
        ];
    }

    // =========================================================================
    // 8. SALON STAFF (`salon_staff`)
    // =========================================================================

    private function buildSalonStaffManual(User $viewer, array $t): array
    {
        $punctualityTarget = $t['punctuality_target_pct'];

        return [
            'mission' => 'Deliver 5-star treatments following Laleen Service Steps, arrive on time for every shift, maintain zero service complaints, and manage your profile inside the Staff Portal.',
            'crm_hub' => 'My Profile (Staff Self-Service Portal: Overview, Performance, Skills, Contracts, Documents, Leaves)',
            'routine' => [
                'daily' => [
                    'Check your shift schedule in My Profile and clock in on time before shift start.',
                    'Review client allergy notes with Reception and execute every treatment per approved Service Steps.',
                    'Suggest relevant add-on care or retail upgrades genuinely suited to the client\'s needs.',
                ],
                'weekly' => [
                    'Check My Profile → Performance after Tuesday to review your Weekly Evaluation score and feedback.',
                    'Review active Monthly Offers so you know current salon promos and packages.',
                ],
                'monthly' => [
                    "Keep Weekly Evaluation average ≥ 4.0/5.0, Punctuality ≥ {$punctualityTarget}%, and Complaints at 0.",
                    'Submit annual or sick leave requests early inside My Profile → Leaves with medical certificates if applicable.',
                ],
            ],
            'workflows' => [
                [
                    'id' => 'ss-portal-daily',
                    'icon' => 'bx-id-card',
                    'title' => 'Schedule, Check-In & Performance Tracking',
                    'crm_path' => 'My Profile → Overview & Performance',
                    'target' => "≥ {$punctualityTarget}% Punctuality · ≥ 4.0 Eval",
                    'steps' => [
                        ['title' => 'Check Shift Schedule', 'desc' => 'Open [[My Profile → Overview]] to verify your weekly branch shifts and scheduled start times.'],
                        ['title' => 'Clock In On Time', 'desc' => 'Arrive early so every attended day records as [[Present]] rather than [[Late]].'],
                        ['title' => 'Review Live KPIs', 'desc' => 'Open [[My Profile → Performance]] to see evaluation averages, complaints, punctuality, and services done.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open My Profile ↗', 'portal.profile', 'portal_only', null, ['tab' => 'performance'], 'bx-bar-chart-alt-2'),
                ],
                [
                    'id' => 'ss-service-standards',
                    'icon' => 'bx-spa',
                    'title' => 'Treatment Quality & Zero-Complaint Care',
                    'crm_path' => 'My Profile → Skills',
                    'target' => '0 Service Complaints',
                    'steps' => [
                        ['title' => 'Confirm Consultation First', 'desc' => 'Align on exact style, shade, sensitivity, and timing with the client before starting the service.'],
                        ['title' => 'Follow Hygiene & Steps', 'desc' => 'Sanitize tools between every guest and deliver every treatment step without rushing.'],
                        ['title' => 'Hand Off Cleanly', 'desc' => 'Inform Reception of any chair add-on or retail recommendation before checkout.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'View My Skills ↗', 'portal.profile', 'portal_only', null, ['tab' => 'skills'], 'bx-spa'),
                ],
                [
                    'id' => 'ss-leaves-docs',
                    'icon' => 'bx-file',
                    'title' => 'Leave Requests, Documents & Contracts',
                    'crm_path' => 'My Profile → Leaves / Documents / Contracts',
                    'target' => 'Self-Service Portal',
                    'steps' => [
                        ['title' => 'Request Leave In Advance', 'desc' => 'Submit Annual or Sick Leave inside [[My Profile → Leaves]] and upload medical certificates when sick.'],
                        ['title' => 'Keep IDs Up To Date', 'desc' => 'Upload renewed QID, passport, or health card files inside [[My Profile → Documents]].'],
                        ['title' => 'Access Signed Contract', 'desc' => 'View or download your employment contract PDF securely using your 4-digit PIN in [[Contracts]].'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Leaves & Docs ↗', 'portal.profile', 'portal_only', null, ['tab' => 'leaves'], 'bx-calendar-event'),
                ],
            ],
            'kpi' => [
                'headline' => 'Up to 3 Equal Scored Pillars + 2 Informational Production Cards',
                'formula_note' => 'Your overall percentage averages active scored pillars equally. Service count and QAR value are informational only (unscored).',
                'pillars' => [
                    [
                        'name' => 'Weekly Evaluation Average',
                        'weight' => 'Equal Scored Pillar',
                        'target' => '≥ 4.0 / 5.0 (80%+)',
                        'details' => 'Average of weekly Monday–Tuesday Salon Manager evaluations across technique, hygiene, and client care.',
                    ],
                    [
                        'name' => 'Complaints Count',
                        'weight' => 'Equal Scored Pillar',
                        'target' => '0 Complaints (100%)',
                        'details' => 'Starts at 100% with 0 logged service complaints; each complaint deducts 25 percentage points.',
                    ],
                    [
                        'name' => 'Check-In Time Punctuality',
                        'weight' => 'Equal Scored Pillar',
                        'target' => "≥ {$punctualityTarget}% On-Time",
                        'details' => 'Percentage of attended check-ins marked Present on time vs Late (scheduled off days and absences ignored).',
                    ],
                    [
                        'name' => 'MTD Service Production (Informational)',
                        'weight' => 'Unscored',
                        'target' => 'Reference Only',
                        'details' => 'Displays completed & paid Services Done and total QAR Service Value for your own tracking.',
                    ],
                ],
                'bands' => [
                    ['range' => '≥ 80% / All Pass', 'label' => 'Passing (Emerald)', 'tone' => 'emerald'],
                    ['range' => '50% – 79.9%', 'label' => 'Needs Coaching (Amber)', 'tone' => 'amber'],
                    ['range' => '< 50%', 'label' => 'Action Required (Rose)', 'tone' => 'rose'],
                ],
            ],
            'rules' => [
                ['type' => 'do', 'text' => 'Check My Profile every week to track your evaluation feedback, leave balance, and attendance record.'],
                ['type' => 'do', 'text' => 'Escalate any unhappy client to your Salon Manager immediately before the client leaves the chair.'],
                ['type' => 'dont', 'text' => 'Never share your Staff Portal password or 4-digit contract PIN with anyone.'],
                ['type' => 'dont', 'text' => 'Never skip uploading sick-leave medical certificates or informing your manager before shift start.'],
            ],
            'quick_links' => $this->compactLinks([
                $this->authorizeLink($viewer, 'My Profile Overview', 'portal.profile', 'portal_only', null, ['tab' => 'overview'], 'bx-user'),
                $this->authorizeLink($viewer, 'My Performance', 'portal.profile', 'portal_only', null, ['tab' => 'performance'], 'bx-bar-chart-alt-2'),
                $this->authorizeLink($viewer, 'My Leaves', 'portal.profile', 'portal_only', null, ['tab' => 'leaves'], 'bx-calendar-event'),
                $this->authorizeLink($viewer, 'My Contracts', 'portal.profile', 'portal_only', null, ['tab' => 'contracts'], 'bx-file'),
            ]),
        ];
    }

    // =========================================================================
    // 9. LEGAL TEAM (`legal_team`)
    // =========================================================================

    private function buildLegalTeamManual(User $viewer, array $t): array
    {
        $legalTarget = $t['legal_completion_target_pct'];

        return [
            'mission' => "Keep all Laleen Salon legal filings, branch licenses, and staff compliance tasks ≥ {$legalTarget}% completed on time with 0 overdue items.",
            'crm_hub' => 'Legal Tasks (Strictly Isolated Workspace: Laleen Salon Work + Legal Documents Vault)',
            'routine' => [
                'daily' => [
                    'Open Legal Tasks → Laleen Salon Work and prioritize tasks with upcoming or active deadlines.',
                    'Update status (Pending → Under Process → Completed) and add clear progress remarks.',
                ],
                'weekly' => [
                    'Review the Legal Documents Vault (Branch Licenses & Staff Legal Docs) for upcoming expiries.',
                    'Flag any Hold / missing-document blockers clearly inside [[Why Pending]] so Ops Lead can unblock them.',
                ],
                'monthly' => [
                    "Maintain ≥ {$legalTarget}% monthly task completion and 0 overdue compliance tasks.",
                    'Upload finalized PDFs, renewals, and official receipts into the Documents Vault immediately upon completion.',
                ],
            ],
            'workflows' => [
                [
                    'id' => 'lg-work-queue',
                    'icon' => 'bx-briefcase-alt-2',
                    'title' => 'Managing Laleen Salon Work Tasks',
                    'crm_path' => 'Legal Tasks → Laleen Salon Work',
                    'target' => "≥ {$legalTarget}% MTD Completion",
                    'steps' => [
                        ['title' => 'Review Assigned Filings', 'desc' => 'Filter active Pending, Under Process, and Hold tasks sorted by deadline priority.'],
                        ['title' => 'Update Live Status & Notes', 'desc' => 'Record government portal references, submission dates, or blockers inside [[Remarks]] and [[Why Pending]].'],
                        ['title' => 'Mark Completed On Time', 'desc' => 'Switch status to [[Completed]] on or before the deadline date (Asia/Qatar time) for on-time credit.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Salon Work ↗', 'legal.tasks.index', 'legal_only', null, ['tab' => 'work'], 'bx-briefcase-alt-2'),
                ],
                [
                    'id' => 'lg-vault',
                    'icon' => 'bx-folder',
                    'title' => 'Legal Documents Vault & Renewals',
                    'crm_path' => 'Legal Tasks → Documents Vault (Branch & Staff)',
                    'target' => '0 Expired Licenses',
                    'steps' => [
                        ['title' => 'Check Expiry Alerts', 'desc' => 'Review Branch CR, municipality licenses, leases, and Staff QID/visa expiries sorted soonest first.'],
                        ['title' => 'Upload Final Filings', 'desc' => 'Attach clean scanned PDFs with exact expiry dates right after renewal approval.'],
                        ['title' => 'Maintain Clean Audit Trail', 'desc' => 'Keep Branch and Staff vaults separated and labeled clearly for instant inspection.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Documents Vault ↗', 'legal.tasks.index', 'legal_only', null, ['tab' => 'vault'], 'bx-folder'),
                ],
            ],
            'kpi' => [
                'headline' => '2 Equal Legal Compliance Pillars (50% Each)',
                'formula_note' => 'Both pillars carry equal 50% weight in Asia/Qatar time. If zero tasks are due/completed in a month, MTD Completion stays neutral at 100%.',
                'pillars' => [
                    [
                        'name' => 'MTD Legal Task Completion',
                        'weight' => '50%',
                        'target' => "≥ {$legalTarget}% Completed",
                        'details' => 'Percentage of tasks due or completed within the month that reach Completed status (tracks on-time vs late completions).',
                    ],
                    [
                        'name' => 'Overdue & Active Compliance',
                        'weight' => '50%',
                        'target' => '0 Overdue Tasks (100%)',
                        'details' => 'Starts at 100% with 0 open tasks past their deadline; each overdue task deducts 25 percentage points.',
                    ],
                ],
                'bands' => [
                    ['range' => '≥ 80% / Both Pass', 'label' => 'On Track (Emerald)', 'tone' => 'emerald'],
                    ['range' => '50% – 79.9%', 'label' => 'Needs Attention (Amber)', 'tone' => 'amber'],
                    ['range' => '< 50%', 'label' => 'Overdue Risk (Rose)', 'tone' => 'rose'],
                ],
            ],
            'rules' => [
                ['type' => 'do', 'text' => 'Always enter a clear [[Why Pending]] note whenever a filing is waiting on a branch signature or fee payment.'],
                ['type' => 'do', 'text' => 'Upload renewed licenses and QIDs with accurate expiry dates on the same day they are issued.'],
                ['type' => 'dont', 'text' => 'Never leave a completed filing open past its deadline — overdue tasks deduct 25% each until closed.'],
                ['type' => 'dont', 'text' => 'Never store confidential salon licenses or staff legal documents outside the CRM Documents Vault.'],
            ],
            'quick_links' => $this->compactLinks([
                $this->authorizeLink($viewer, 'Laleen Salon Work', 'legal.tasks.index', 'legal_only', null, ['tab' => 'work'], 'bx-briefcase-alt-2'),
                $this->authorizeLink($viewer, 'Documents Vault', 'legal.tasks.index', 'legal_only', null, ['tab' => 'vault'], 'bx-folder'),
            ]),
        ];
    }

    // =========================================================================
    // 10. ADMIN (`admin`)
    // =========================================================================

    private function buildAdminManual(User $viewer, array $t): array
    {
        $auditsPerWeek = $t['weekly_branch_audits_target'];

        return [
            'mission' => 'Govern company-wide KPIs, approve Influencer Collaborations & Monthly Offers, execute Branch Mystery Shopper audits, oversee Finance P&L, and manage Staff Access.',
            'crm_hub' => 'Dashboard · Executive KPIs · Marketing (Content / SMM / Ads) · Finance · Operations · Staff & Access · Stock · Legal Tasks',
            'routine' => [
                'daily' => [
                    'Scan Home Dashboard Split Scorecards (bottleneck-first sorted) and Command Center telemetry.',
                    'Approve or request changes on pending Influencer Collaborations after checking screening & dress code.',
                    'Verify Blind EOD Close submissions and branch cash/card reconciliation in Finance.',
                ],
                'weekly' => [
                    "Conduct Branch Mystery Shopper evaluations ({$auditsPerWeek}/week per branch where assigned).",
                    'Conduct and log routine 15-point Chat QA evaluations in the CRM so the Sales Coordinator can review results and coach chat agents.',
                    'Verify Friday Drive Audits, twice-weekly DM Spot Checks, and Mon–Tue Manager Evaluation completion.',
                    'Audit open complaints, Google Review recoveries, and weekly branch stock health across both locations.',
                ],
                'monthly' => [
                    'Calibrate Marketing Content & SMM KPI Settings (video targets, story targets, inbound targets, probation stage).',
                    'Audit Branch P&L, Staff Payroll/Overtime/Deductions, and review Roles & Access permissions.',
                ],
            ],
            'workflows' => [
                [
                    'id' => 'adm-kpi-governance',
                    'icon' => 'bx-crown',
                    'title' => 'Executive KPI & Audit Governance',
                    'crm_path' => 'Executive KPIs · Operations → Branch Evaluations & Chat QA',
                    'target' => 'All Teams Accountable',
                    'steps' => [
                        ['title' => 'Review All Scorecards', 'desc' => 'Open [[Executive KPIs]] to inspect Marketing, Sales, Social Media, Salon Managers, Salon Staff, and Legal Team.'],
                        ['title' => 'Grade Official Audits', 'desc' => 'Conduct and log [[Branch Evaluations]] and routine 15-point [[Chat Evaluations]] in the CRM for the Sales Coordinator to review and act on with chat agents.'],
                        ['title' => 'Calibrate Monthly Settings', 'desc' => 'Adjust monthly targets inside [[Marketing → Content → Settings]] or [[Social Media Management → Settings]].'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Executive KPIs ↗', 'kpi.hub', 'admin', null, [], 'bx-line-chart'),
                ],
                [
                    'id' => 'adm-approvals',
                    'icon' => 'bx-check-shield',
                    'title' => 'Influencer Approvals, Offers & Overrides',
                    'crm_path' => 'Marketing → Social Media Management → Influencers · Services → Monthly Offers',
                    'target' => 'Admin Gate',
                    'steps' => [
                        ['title' => 'Approve Screened Creators', 'desc' => 'Inspect Brand Fit, Hair Length, Spoken Language, and [[Shoot Dress Code]] before clicking [[Approve]].'],
                        ['title' => 'Publish Monthly Offers', 'desc' => 'Create or toggle active salon offers in [[Monthly Offers]] so all staff and chat agents stay aligned.'],
                        ['title' => 'Handle Package Overrides', 'desc' => 'Use [[Manage / Extend]] on a Client 360 profile (with audit reason) when approving expired Combo extensions.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Influencers ↗', 'kpi.social-media.influencers', 'admin', null, [], 'bx-star'),
                ],
                [
                    'id' => 'adm-finance-access',
                    'icon' => 'bx-wallet',
                    'title' => 'Finance P&L, Complaints & Staff Access',
                    'crm_path' => 'Finance · Staff Management → Roles & Access / Payroll',
                    'target' => 'Cash Basis & Clean RBAC',
                    'steps' => [
                        ['title' => 'Audit Branch P&L & EOD', 'desc' => 'Review Old Airport and Al Wakrah cash-basis revenue, Blind EOD Close variance, and branch expenses.'],
                        ['title' => 'Finalize HR Outcomes', 'desc' => 'Review resolved complaints for formal notices or payroll deductions inside [[Staff Management]].'],
                        ['title' => 'Manage Roles & Access', 'desc' => 'Provision active roles, verify per-module permissions, and deactivate departed logins immediately.'],
                    ],
                    'action' => $this->authorizeLink($viewer, 'Open Finance ↗', 'appointments.revenue.index', 'admin', null, [], 'bx-wallet'),
                ],
            ],
            'kpi' => [
                'headline' => 'Company Governance & Branch Execution Audits',
                'formula_note' => 'Admins oversee all team scorecards on Executive KPIs. Where Branch Execution Audits are assigned, each branch tracks weekly audit cadence.',
                'pillars' => [
                    [
                        'name' => 'Old Airport Branch Evaluations',
                        'weight' => '50% (Where Assigned)',
                        'target' => "{$auditsPerWeek} Audits / Week",
                        'details' => 'Scales by elapsed Mondays in the month; attributed strictly to evaluations submitted under the auditor\'s login.',
                    ],
                    [
                        'name' => 'Al Wakrah Branch Evaluations',
                        'weight' => '50% (Where Assigned)',
                        'target' => "{$auditsPerWeek} Audits / Week",
                        'details' => 'Scales by elapsed Mondays in the month; feeds both branch Mystery Shopper scores and auditor attainment.',
                    ],
                    [
                        'name' => 'Executive Team Health',
                        'weight' => 'Oversight',
                        'target' => 'All Departments On Target',
                        'details' => 'Monitors every active role scorecard live across Dashboard, Executive KPIs, and Command Center.',
                    ],
                ],
                'bands' => [
                    ['range' => '≥ 80% / Targets Met', 'label' => 'Healthy Operations (Emerald)', 'tone' => 'emerald'],
                    ['range' => '50% – 79.9%', 'label' => 'Coaching Needed (Amber)', 'tone' => 'amber'],
                    ['range' => '< 50%', 'label' => 'Immediate Escalation (Rose)', 'tone' => 'rose'],
                ],
            ],
            'rules' => [
                ['type' => 'do', 'text' => 'Inspect Creator Screening & Shoot Dress Code before approving any Influencer Collaboration brief.'],
                ['type' => 'do', 'text' => 'Deactivate departed staff accounts in Roles & Access instead of deleting them to preserve audit history.'],
                ['type' => 'dont', 'text' => 'Never share Admin credentials with branch, chat, or remote staff — assign their exact role preset.'],
                ['type' => 'dont', 'text' => 'Never leave a month with 0 Branch Mystery Shopper evaluations — un-audited branches default to 0%.'],
            ],
            'quick_links' => $this->compactLinks([
                $this->authorizeLink($viewer, 'Dashboard', 'dashboard', 'admin', null, [], 'bx-home-smile'),
                $this->authorizeLink($viewer, 'Command Center', 'command-center.index', 'admin', null, [], 'bx-radar'),
                $this->authorizeLink($viewer, 'Executive KPIs', 'kpi.hub', 'admin', null, [], 'bx-line-chart'),
                $this->authorizeLink($viewer, 'Marketing Hub', 'kpi.marketing.index', 'admin', null, [], 'bx-bullseye'),
                $this->authorizeLink($viewer, 'Finance P&L', 'appointments.revenue.index', 'admin', null, [], 'bx-wallet'),
                $this->authorizeLink($viewer, 'Branch Audits', 'kpi.branch-evaluation.index', 'admin', null, [], 'bx-store'),
                $this->authorizeLink($viewer, 'Roles & Access', 'users.index', 'super_admin', null, [], 'bx-key'),
            ]),
        ];
    }
}
