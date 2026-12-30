<?php

namespace Tests\Feature;

use App\Models\SocialMediaKpiSetting;
use App\Models\Staff;
use App\Models\User;
use App\Support\RoleManualBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CrmGuideModuleTest extends TestCase
{
    use RefreshDatabase;

    private function makeActiveUserForRole(string $roleKey, ?string $email = null): User
    {
        return User::factory()->create([
            'name' => 'Team Member ' . ucwords(str_replace('_', ' ', $roleKey)),
            'email' => $email ?? ("member.{$roleKey}@laleen.test"),
            'role' => $roleKey,
            'is_active' => true,
            'permissions' => User::defaultPermissionsForRole($roleKey),
        ]);
    }

    public function test_guest_and_deactivated_users_cannot_access_guide(): void
    {
        $this->get(route('guide.index'))
            ->assertRedirect('/login');

        $deactivated = User::factory()->create([
            'role' => 'agent',
            'is_active' => false,
            'permissions' => User::defaultPermissionsForRole('agent'),
        ]);

        $this->actingAs($deactivated)
            ->get(route('guide.index'))
            ->assertRedirect('/login');

        $this->assertGuest();
    }

    public function test_every_active_role_with_guide_access_defaults_to_its_own_manual_and_shows_ten_role_switcher(): void
    {
        $guideRoles = [
            'admin' => 'Company Governance &amp; Branch Execution Audits',
            'ops_lead' => 'Remote Teams Attainment (Strict 100% Pass Rule)',
            'sales_coordinator' => '3 Equal Pillars (33.3% Each)',
            'salon_manager' => '4 Equal Branch Pillars (25% Each; 33.3% If Stock Unconfigured)',
            'agent' => '13 Confirmed Bookings/Day &amp; Chat Quality',
            'marketing_specialist' => '3 Equal Paid Ads Pillars (33.3% Each on Executive KPIs)',
            'social_media_editor' => '25 Videos/Mo',
            'social_media_agent' => 'DM &amp; Comment Management',
        ];

        foreach ($guideRoles as $roleKey => $expectedSignature) {
            $user = $this->makeActiveUserForRole($roleKey, "default.{$roleKey}@laleen.test");

            $response = $this->actingAs($user)
                ->get(route('guide.index'))
                ->assertOk()
                ->assertSee('CRM Guide & SOPs')
                ->assertSee('Laleen Team Guide')
                ->assertSee('Role manuals, CRM workflows, and live KPI scorecards.')
                ->assertSee('Role Manuals')
                ->assertSee('Presentations')
                ->assertSee('Ideas')
                ->assertSee('Print PDF')
                ->assertSee('placeholder="Search manual..."', false)
                ->assertSee('id="gdRoleSelect"', false)
                ->assertSee('data-active-role="' . $roleKey . '"', false)
                ->assertSee('data-viewer-role="' . $roleKey . '"', false)
                ->assertSee(User::ACTIVE_ROLES[$roleKey] . ' (Your Role)')
                ->assertDontSee('data-my-role-link', false)
                ->assertDontSee('rm-role-pill', false)
                ->assertSee('Your Role')
                ->assertSee('1. Your Routine')
                ->assertSee('2. How You Work in the CRM')
                ->assertSee('3. How Your KPI Score Works')
                ->assertSee('4. Non-Negotiable Rules')
                ->assertSee($expectedSignature, false);

            // All 10 active roles must be available inside the single-row Role Selector dropdown
            foreach (array_keys(User::ACTIVE_ROLES) as $activeRoleSlug) {
                $response->assertSee('data-role-option="' . $activeRoleSlug . '"', false);
            }
        }
    }

    public function test_any_guide_user_can_switch_across_all_ten_role_manuals_and_legacy_preview_role_aliases(): void
    {
        $chatAgent = $this->makeActiveUserForRole('agent', 'switcher.agent@laleen.test');

        // Chat Agent can browse all 10 active role manuals via ?role={role_key}
        foreach (User::ACTIVE_ROLES as $roleKey => $roleLabel) {
            $resp = $this->actingAs($chatAgent)
                ->get(route('guide.index', ['role' => $roleKey]))
                ->assertOk()
                ->assertSee('data-active-role="' . $roleKey . '"', false)
                ->assertSee('data-viewer-role="agent"', false)
                ->assertSee($roleLabel);

            if ($roleKey === 'agent') {
                $resp->assertSee('<span class="rm-your-role-pill">Your Role</span>', false)
                    ->assertDontSee('data-my-role-link', false);
            } else {
                $resp->assertDontSee('<span class="rm-your-role-pill">Your Role</span>', false)
                    ->assertSee('data-my-role-link', false)
                    ->assertSee('>My Role</a>', false);
            }
        }

        // Backward-compatible ?preview_role= aliases resolve cleanly onto canonical active roles
        $aliases = [
            'branch_manager' => 'salon_manager',
            'manager' => 'salon_manager',
            'marketing' => 'marketing_specialist',
            'frontdesk' => 'salon_manager',
            'social_media_editor' => 'social_media_editor',
            'social_media_agent' => 'social_media_agent',
            'all' => 'agent', // falls back cleanly to viewer's own role
        ];

        foreach ($aliases as $alias => $expectedRole) {
            $this->actingAs($chatAgent)
                ->get(route('guide.index', ['preview_role' => $alias]))
                ->assertOk()
                ->assertSee('data-active-role="' . $expectedRole . '"', false);
        }
    }

    public function test_clickable_deep_links_strictly_respect_logged_in_viewer_permissions(): void
    {
        // 1. Chat Agent viewing Admin manual sees text workflow & CRM paths, but ZERO Admin/Finance/Roles links
        $chatAgent = $this->makeActiveUserForRole('agent', 'perms.agent@laleen.test');

        $agentViewingAdmin = $this->actingAs($chatAgent)
            ->get(route('guide.index', ['role' => 'admin']))
            ->assertOk()
            ->assertSee('Executive KPI &amp; Audit Governance', false)
            ->assertSee('Finance P&amp;L, Complaints &amp; Staff Access', false)
            ->assertDontSee(route('appointments.revenue.index'), false)
            ->assertDontSee(route('users.index'), false)
            ->assertDontSee(route('command-center.index'), false)
            ->assertDontSee('5. Quick Access Links');

        // Chat Agent viewing Social Media Editor manual sees full text workflow, but NO Content Hub / Drive / Graphic shortcuts
        $this->actingAs($chatAgent)
            ->get(route('guide.index', ['role' => 'social_media_editor']))
            ->assertOk()
            ->assertSee('Monthly Content Calendar')
            ->assertSee('Marketing → Content → Monthly Content Calendar')
            ->assertDontSee('Open Content Calendar ↗')
            ->assertDontSee('Open Graphic Posts ↗')
            ->assertDontSee('Open Asset Management ↗');

        // Chat Agent viewing Salon Manager manual sees text, NO Finance Sales Ledger or Branch Stock links
        $this->actingAs($chatAgent)
            ->get(route('guide.index', ['role' => 'salon_manager']))
            ->assertOk()
            ->assertSee('Floor Bookings, Combos &amp; Blind EOD Close', false)
            ->assertDontSee(route('appointments.revenue.index', ['tab' => 'sales-ledger']), false)
            ->assertDontSee(route('stock.index'), false);

        // 2. Social Media Editor viewing Marketing Specialist manual gets ZERO Paid Ads links (deny-social-media)
        $smEditor = $this->makeActiveUserForRole('social_media_editor', 'perms.editor@laleen.test');
        $this->actingAs($smEditor)
            ->get(route('guide.index', ['role' => 'marketing_specialist']))
            ->assertOk()
            ->assertSee('Paid Ads Lead Attribution')
            ->assertDontSee(route('kpi.ads.index'), false)
            ->assertDontSee(route('kpi.ads-plan.index'), false)
            ->assertDontSee(route('marketing.ads.index'), false);

        // 3. Regular Admin sees Finance & Branch Audits, but NOT Super-Admin Roles & Access link
        $regularAdmin = $this->makeActiveUserForRole('admin', 'regular.admin@laleen.qa');
        $this->actingAs($regularAdmin)
            ->get(route('guide.index', ['role' => 'admin']))
            ->assertOk()
            ->assertSee(route('appointments.revenue.index'), false)
            ->assertSee(route('kpi.branch-evaluation.index'), false)
            ->assertDontSee(route('users.index'), false);

        // 4. Super-Admin sees Roles & Access shortcut cleanly
        $superAdmin = $this->makeActiveUserForRole('admin', 'afnanakbarghulam@gmail.com');
        $this->actingAs($superAdmin)
            ->get(route('guide.index', ['role' => 'admin']))
            ->assertOk()
            ->assertSee(route('users.index'), false);
    }

    public function test_live_kpi_targets_and_dynamic_settings_sync_accurately_across_all_ten_roles(): void
    {
        $admin = $this->makeActiveUserForRole('admin', 'kpi.audit.admin@laleen.qa');

        // Default Social Media Editor (Dual-Brand 50/50 Content Execution, 25 videos/mo, 4 stories/day, moodboard, hooks/captions/CTA, 48h Drive, creatives)
        $this->actingAs($admin)
            ->get(route('guide.index', ['role' => 'social_media_editor']))
            ->assertOk()
            ->assertSee('25 Videos/Mo')
            ->assertSee('4 Stories/Day')
            ->assertSee('Laleen Beauty Salon Content Plan')
            ->assertSee('Laleen Rituals Content Plan')
            ->assertSee('50%')
            ->assertSee('No Reel (Stories Only)')
            ->assertSee('Stories Plan')
            ->assertSee('brand moodboard')
            ->assertSee('strong opening hooks')
            ->assertSee('clean captions')
            ->assertSee('booking CTA')
            ->assertSee('offer flyers')
            ->assertSee('price cards')
            ->assertSee('paid ad creatives')
            ->assertSee('48 hours')
            ->assertSee('Branch → Month → Raw / Final')
            ->assertSee('85 – 100')
            ->assertDontSee('Bonus Eligible');

        // Default Social Media Agent (60/40 2-pillar, 15 min SLA, 100% WhatsApp routing, offer feedback, NO Influencer KPI)
        $this->actingAs($admin)
            ->get(route('guide.index', ['role' => 'social_media_agent']))
            ->assertOk()
            ->assertSee('60%')
            ->assertSee('40%')
            ->assertSee('2-Pillar 100-Point Scorecard')
            ->assertSee('15 minutes')
            ->assertSee('≤ 15 Min')
            ->assertSee('100% WhatsApp routing')
            ->assertDontSee('Influencer Collaborations')
            ->assertDontSee('Creator Screening &amp; Shoot Details', false)
            ->assertSee('DM customer feedback and competitor insights')
            ->assertSee('monthly offer planning')
            ->assertDontSee('Bonus Eligible');

        // Marketing Specialist (15,000 QAR/month per branch, 30,000 QAR combined, >= 20%)
        $this->actingAs($admin)
            ->get(route('guide.index', ['role' => 'marketing_specialist']))
            ->assertOk()
            ->assertSee('15,000 QAR / Month')
            ->assertSee('30,000 QAR')
            ->assertSee('≥ 20%');

        // Chat Agent (7.5h/day, shift check-ins & handovers, combos/offers, cancelled/no-shows, branch escalation, 13 confirmed/day, >= 85.0% QA)
        $this->actingAs($admin)
            ->get(route('guide.index', ['role' => 'agent']))
            ->assertOk()
            ->assertSee('7.5 hours/day')
            ->assertSee('daily shift check-in on time')
            ->assertSee('shift handover notes')
            ->assertSee('combos')
            ->assertSee('active monthly offers')
            ->assertSee('cancelled bookings')
            ->assertSee('no-shows')
            ->assertSee('branch managers')
            ->assertSee('escalate complex service consultations')
            ->assertSee('13 confirmed bookings/day')
            ->assertSee('cancelled, soft-deleted, and Salon Staff bookings do not count')
            ->assertSee('≥ 85.0%')
            ->assertSee('Leads &amp; Daily Follow-Ups', false)
            ->assertSee('Booking &amp; Live Availability', false)
            ->assertSee('Services, Offers &amp; Escalations', false)
            ->assertSee('Service Steps');

        // Sales Coordinator (plain professional English, Management-owned Chat QA, 4 live KPIs + Core Operational Standards)
        $this->actingAs($admin)
            ->get(route('guide.index', ['role' => 'sales_coordinator']))
            ->assertOk()
            ->assertSee('Monday weekly off')
            ->assertSee('26 / Day')
            ->assertSee('780 per 30-Day Month')
            ->assertSee('≥ 85.0%')
            ->assertSee('Management grades the chats; the Sales Coordinator coaches agents and makes sure mistakes are fixed.')
            ->assertSee('Review management&#039;s completed 15-point Chat QA evaluations', false)
            ->assertSee('≥ 30.0%')
            ->assertSee('What Happened')
            ->assertSee('Saturday Evening (4:30 PM – 12:00 AM PKT)')
            ->assertSee('Sunday Morning (9:00 AM – 4:30 PM PKT)')
            ->assertSee('Marketing &amp; Paid Ads Coordination', false)
            ->assertSee('Marketing Specialist')
            ->assertSee('Google Reviews')
            ->assertSee('hiring, onboarding, and full CRM/sales training')
            ->assertSee('Daily Bookings')
            ->assertSee('Appointment Calendar')
            ->assertSee('Ads Lists')
            ->assertSee('Agent Daily Target Reports')
            ->assertSee('Ongoing Operational Ownership')
            ->assertDontSee('Log routine 15-point Chat QA evaluations')
            ->assertDontSee('never 0 graded')
            ->assertDontSee('Never 0 Graded')
            ->assertDontSee('liaise')
            ->assertDontSee('conversion bottlenecks')
            ->assertDontSee('CRM hygiene')
            ->assertDontSee('usability improvements')
            ->assertDontSee('Prorated MTD');

        // Admin manual confirms management conducts & logs routine 15-point Chat QA evaluations for Sales Coordinator review
        $this->actingAs($admin)
            ->get(route('guide.index', ['role' => 'admin']))
            ->assertOk()
            ->assertSee('Conduct and log routine 15-point Chat QA evaluations in the CRM so the Sales Coordinator can review results and coach chat agents.');

        // Salon Manager (100% Mon-Tue, >= 85% Mystery Shopper, <= 48h & 0 Open, >= 85% Stock Health, Blind EOD Close, 1,700 QAR)
        $this->actingAs($admin)
            ->get(route('guide.index', ['role' => 'salon_manager']))
            ->assertOk()
            ->assertSee('100% Roster (Mon–Tue)')
            ->assertSee('≥ 85% Average')
            ->assertSee('≤ 48h &amp; 0 Open', false)
            ->assertSee('≥ 85% Above Par')
            ->assertSee('Blind EOD Close')
            ->assertSee('1,700 QAR');

        // Ops Lead (4 / 4 remote teams passing)
        $this->actingAs($admin)
            ->get(route('guide.index', ['role' => 'ops_lead']))
            ->assertOk()
            ->assertSee('4 / 4 Remote Teams Passing')
            ->assertSee('Strict 100% Pass Rule');

        // Salon Staff (>= 4.0 / 5.0, 0 Complaints, >= 90% On-Time)
        $this->actingAs($admin)
            ->get(route('guide.index', ['role' => 'salon_staff']))
            ->assertOk()
            ->assertSee('≥ 4.0 / 5.0')
            ->assertSee('0 Complaints')
            ->assertSee('≥ 90% On-Time');

        // Legal Team (>= 85% Completed, 0 Overdue Tasks)
        $this->actingAs($admin)
            ->get(route('guide.index', ['role' => 'legal_team']))
            ->assertOk()
            ->assertSee('≥ 85% Completed')
            ->assertSee('0 Overdue Tasks');

        // Dynamic SocialMediaKpiSetting auto-sync updates Editor & Agent manuals immediately
        SocialMediaKpiSetting::create([
            'month_key' => now('Asia/Qatar')->format('Y-m'),
            'user_id' => null,
            'monthly_videos_target' => 30,
            'daily_stories_target' => 5,
            'influencers_per_branch_target' => 3,
            'inbound_queries_target' => 120,
            'is_baseline_month' => false,
            'employment_stage' => SocialMediaKpiSetting::STAGE_CONFIRMED,
            'updated_by' => $admin->id,
        ]);

        $this->actingAs($admin)
            ->get(route('guide.index', ['role' => 'social_media_editor']))
            ->assertOk()
            ->assertSee('30 Videos/Mo')
            ->assertSee('5 Stories/Day');

        $this->actingAs($admin)
            ->get(route('guide.index', ['role' => 'social_media_agent']))
            ->assertOk()
            ->assertDontSee('Influencer Collaborations')
            ->assertSee('120 Qualified Queries / Month');
    }

    public function test_outdated_legacy_text_dev_noise_and_hardcoded_names_are_completely_absent_across_all_ten_manuals(): void
    {
        $admin = $this->makeActiveUserForRole('admin', 'clean.audit@laleen.qa');

        $forbiddenPhrases = [
            'Outbound Reactivation',
            'Due Back',
            'Silent Clients',
            'Legacy 7k',
            'Package Renewals',
            'No-Double-Messaging Shield',
            'Promote to Lead',
            '2,500 QAR',
            '4 Reels',
            '>2h Social SLA',
            'packages:expire',
            'kpi:sync-ad-leads',
            'php artisan test',
            'Kept even if client Cancels',
            'CLI Maintenance',
            'Server-filtered view',
            '5-second visual playbooks',
            'Sana',
            'Ayan',
            'Laden',
            'Arbab',
            'Areeba',
            'Ahana',
            'Sundus',
            'Zoya',
            'Ahmad',
            'Hassaan',
            'Minal',
            'PKR',
            'salary',
            'Salary',
            'Bonus Eligible',
            'bonus',
            'Bonus',
        ];

        foreach (array_keys(User::ACTIVE_ROLES) as $roleKey) {
            $fullHtml = (string) $this->actingAs($admin)
                ->get(route('guide.index', ['role' => $roleKey]))
                ->assertOk()
                ->getContent();

            $startPos = strpos($fullHtml, 'id="gdSectionGuides"');
            $endPos = strpos($fullHtml, 'id="gdSectionPresentations"');
            $this->assertNotFalse($startPos);
            $this->assertNotFalse($endPos);
            $guidesHtml = substr($fullHtml, (int) $startPos, (int) $endPos - (int) $startPos);

            foreach ($forbiddenPhrases as $phrase) {
                $this->assertStringNotContainsString(
                    $phrase,
                    $guidesHtml,
                    "Forbidden legacy/outbound/hardcoded phrase '{$phrase}' appeared in role manual '{$roleKey}'."
                );
            }

            // Ensure no bonus/salary monetary amounts appear in any manual
            $this->assertDoesNotMatchRegularExpression(
                '/\b\d[\d,]*(?:\.\d+)?\s*(?:QAR|PKR|USD)\s*(?:salary|bonus|commission|stipend)\b/i',
                $guidesHtml,
                "Salary or bonus amount leaked into role manual '{$roleKey}'."
            );
            $this->assertDoesNotMatchRegularExpression(
                '/\b(?:salary|bonus|commission|stipend)\s*(?:of|:)?\s*\d[\d,]*/i',
                $guidesHtml,
                "Salary or bonus amount leaked into role manual '{$roleKey}'."
            );
        }
    }

    public function test_isolated_salon_staff_and_legal_team_get_role_manuals_drawer_without_breaking_portal_isolation(): void
    {
        // 1. Salon Staff — strictly portal-isolated from /guide & CRM modules, gets drawer inside /my-profile
        $salonUser = $this->makeActiveUserForRole('salon_staff', 'stylist.drawer@laleen.qa');
        Staff::create([
            'name' => 'Stylist Portal Member',
            'branch' => 'old_airport',
            'is_remote' => false,
            'bookable' => true,
            'user_id' => $salonUser->id,
        ]);

        // Remains strictly blocked (403) from /guide and CRM operational routes
        $this->actingAs($salonUser)->get(route('guide.index'))->assertForbidden();
        $this->actingAs($salonUser)->get(route('dashboard'))->assertForbidden();
        $this->actingAs($salonUser)->get(route('appointments.revenue.index'))->assertForbidden();

        // Sees ? Role Manuals trigger + slide-over drawer defaulted to salon_staff with clean Role Selector dropdown
        $portalResp = $this->actingAs($salonUser)
            ->get(route('portal.profile'))
            ->assertOk()
            ->assertSee('Role Manuals')
            ->assertSee('id="roleManualsDrawer"', false)
            ->assertSee('data-default-role="salon_staff"', false)
            ->assertSee('data-drawer-role-select', false)
            ->assertSee('data-drawer-role-option="salon_staff"', false)
            ->assertSee('data-drawer-role-option="admin"', false)
            ->assertSee('data-drawer-my-role', false)
            ->assertSee('Salon Staff (Your Role)')
            ->assertDontSee('rm-role-pill', false)
            ->assertSee('data-drawer-role-panel="salon_staff"', false)
            ->assertSee('data-drawer-role-panel="social_media_editor"', false)
            ->assertSee('data-drawer-role-panel="admin"', false)
            ->assertSee('Check-In Time Punctuality')
            // Zero unauthorized CRM links leaked inside the drawer!
            ->assertDontSee(route('guide.index'), false)
            ->assertDontSee(route('kpi.hub'), false)
            ->assertDontSee(route('appointments.revenue.index'), false)
            ->assertDontSee(route('stock.index'), false)
            ->assertDontSee(route('legal.tasks.index'), false);

        // 2. Legal Team — strictly isolated from /guide & non-legal modules, gets drawer inside /legal-tasks
        $legalUser = $this->makeActiveUserForRole('legal_team', 'counsel.drawer@laleen.qa');

        $this->actingAs($legalUser)->get(route('guide.index'))->assertForbidden();
        $this->actingAs($legalUser)->get(route('dashboard'))->assertForbidden();
        $this->actingAs($legalUser)->get(route('kpi.hub'))->assertForbidden();

        $legalResp = $this->actingAs($legalUser)
            ->get(route('legal.tasks.index'))
            ->assertOk()
            ->assertSee('Role Manuals')
            ->assertSee('id="roleManualsDrawer"', false)
            ->assertSee('data-default-role="legal_team"', false)
            ->assertSee('data-drawer-role-select', false)
            ->assertSee('data-drawer-role-option="legal_team"', false)
            ->assertSee('data-drawer-role-option="ops_lead"', false)
            ->assertSee('data-drawer-my-role', false)
            ->assertSee('Legal Team (Your Role)')
            ->assertDontSee('rm-role-pill', false)
            ->assertSee('data-drawer-role-panel="legal_team"', false)
            ->assertSee('data-drawer-role-panel="ops_lead"', false)
            ->assertSee('data-drawer-role-panel="social_media_agent"', false)
            ->assertSee('MTD Legal Task Completion')
            // Zero unauthorized CRM links leaked inside the drawer!
            ->assertDontSee(route('guide.index'), false)
            ->assertDontSee(route('kpi.hub'), false)
            ->assertDontSee(route('appointments.revenue.index'), false)
            ->assertDontSee(route('stock.index'), false);

        // Role Manuals drawer itself must NOT leak `/my-profile` link for legal_team (EA Inbox nav pill is outside the drawer)
        $legalHtml = $legalResp->getContent();
        $drawerStart = strpos($legalHtml, 'id="roleManualsDrawer"');
        $this->assertNotFalse($drawerStart);
        $drawerSlice = substr($legalHtml, $drawerStart, 80000);
        $this->assertStringNotContainsString('href="' . route('portal.profile') . '"', $drawerSlice);
    }

    public function test_role_manual_builder_covers_exact_active_roles_registry(): void
    {
        $this->assertEqualsCanonicalizing(
            array_keys(User::ACTIVE_ROLES),
            array_keys(RoleManualBuilder::ROLE_META)
        );
    }
}
