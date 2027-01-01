<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\SocialMediaDmSpotCheck;
use App\Models\SocialMediaKpiSetting;
use App\Models\Staff;
use App\Models\StaffComplaint;
use App\Models\User;
use App\Services\Ea\CrmOperationalBible;
use App\Services\Ea\EaRosterAndKpiTelemetryService;
use App\Support\SocialMediaKpiScoreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class KpiOwnershipAndBranchShiftsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $minal;
    private User $laden;
    private User $ahana;
    private User $rhea;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2026, 12, 18, 12, 0, 0, 'Asia/Qatar'));

        $this->admin = User::factory()->create([
            'name' => 'Afnan Akbar',
            'email' => 'afnan.test@laleen.qa',
            'role' => 'admin',
            'additional_roles' => ['social_media_editor'],
            'is_active' => true,
        ]);

        $this->minal = User::factory()->create([
            'name' => 'Minal Abid Hussain',
            'email' => 'minal.test@laleen.qa',
            'role' => 'social_media_agent',
            'permissions' => User::defaultPermissionsForRole('social_media_agent'),
            'is_active' => true,
        ]);

        $this->laden = User::factory()->create([
            'name' => 'Laden',
            'email' => 'laden.test@laleen.qa',
            'role' => 'sales_coordinator',
            'permissions' => User::defaultPermissionsForRole('sales_coordinator'),
            'is_active' => true,
        ]);

        $this->ahana = User::factory()->create([
            'name' => 'Ahana',
            'email' => 'ahana.test@laleen.qa',
            'role' => 'salon_manager',
            'permissions' => User::defaultPermissionsForRole('salon_manager'),
            'is_active' => true,
        ]);
        Staff::create([
            'user_id' => $this->ahana->id,
            'name' => 'Ahana',
            'branch' => 'old_airport',
            'is_remote' => false,
            'employment_type' => 'Salon Manager',
            'bookable' => false,
        ]);

        $this->rhea = User::factory()->create([
            'name' => 'Rhea',
            'email' => 'rhea.test@laleen.qa',
            'role' => 'salon_manager',
            'permissions' => User::defaultPermissionsForRole('salon_manager'),
            'is_active' => true,
        ]);
        Staff::create([
            'user_id' => $this->rhea->id,
            'name' => 'Rhea',
            'branch' => 'wakrah',
            'is_remote' => false,
            'employment_type' => 'Salon Manager',
            'bookable' => false,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_minal_scorecard_uses_2_pillar_60_40_math_with_month_1_baseline_and_influencer_outreach_is_removed(): void
    {
        $month = '2026-12';
        $scoreSvc = app(SocialMediaKpiScoreService::class);

        // 1. Month 1 Baseline Mode: 100% DM SLA scales cleanly to 100/100 (non-penalizing Inbound Queries)
        SocialMediaKpiSetting::create([
            'month_key' => $month,
            'user_id' => null,
            'inbound_queries_target' => null,
            'is_baseline_month' => true,
            'employment_stage' => SocialMediaKpiSetting::STAGE_TRIAL,
            'updated_by' => $this->admin->id,
        ]);

        SocialMediaDmSpotCheck::create([
            'check_date' => '2026-12-10',
            'month_key' => $month,
            'specialist_id' => $this->minal->id,
            'platforms_checked' => ['instagram', 'tiktok', 'facebook'],
            'replied_within_15_min' => true,
            'routed_to_whatsapp_100' => true,
            'checked_by' => $this->admin->id,
        ]);

        $ts = Carbon::create(2026, 12, 12, 11, 0, 0, 'Asia/Qatar')->utc()->toDateTimeString();
        $rows = [];
        for ($i = 0; $i < 10; $i++) {
            $rows[] = [
                'phone' => (string) (55910000 + $i),
                'logged_by_user_id' => $this->minal->id,
                'category' => 'inquiry',
                'categories' => json_encode(['inquiry']),
                'source' => 'organic_instagram',
                'inbound_qualification_status' => Lead::INBOUND_QUAL_QUALIFIED,
                'branch' => 'old_airport',
                'needful_done' => 'yes',
                'created_at' => $ts,
                'updated_at' => $ts,
            ];
        }
        DB::table('leads')->insert($rows);

        $baseline = $scoreSvc->buildAgentScorecard($month, $this->minal);
        $this->assertSame(['inbound_queries', 'dm_management'], array_keys($baseline['pillars']));
        $this->assertArrayNotHasKey('influencers', $baseline['pillars']);
        $this->assertSame(40, $baseline['active_weight']);
        $this->assertEquals(100.0, $baseline['overall_score']);
        $this->assertSame('Target Met', $baseline['band']['label']);

        // 2. Month 2 Target Mode: 10/20 Inbound Queries (50% => 30.0/60) + 100% DM SLA (40.0/40) = 70.0 / 100
        SocialMediaKpiSetting::where('month_key', $month)->update([
            'is_baseline_month' => false,
            'inbound_queries_target' => 20,
        ]);

        $targetMode = $scoreSvc->buildAgentScorecard($month, $this->minal);
        $this->assertSame(100, $targetMode['active_weight']);
        $this->assertEquals(30.0, $targetMode['pillars']['inbound_queries']['points']);
        $this->assertEquals(40.0, $targetMode['pillars']['dm_management']['points']);
        $this->assertEquals(70.0, $targetMode['overall_score']);
        $this->assertSame('Needs Improvement', $targetMode['band']['label']);

        // 3. /kpis UI renders Minal with 2-Pillar 100-Point Scorecard and ZERO Influencer references
        $hubResp = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $month]))
            ->assertOk()
            ->assertSee('Minal Abid Hussain')
            ->assertSee('2-Pillar 100-Point Scorecard')
            ->assertDontSee('3-Pillar 100-Point Scorecard')
            ->assertDontSee('Influencer Collaborations');

        $minalVm = $hubResp->viewData('scorecardViewModels')['sm_agent_' . $this->minal->id];
        $this->assertCount(2, $minalVm['cards']);
        $this->assertSame(['Qualified Inbound Queries', 'DM & Comment Management SLA'], array_column($minalVm['cards'], 'label'));
        $this->assertSame(2, $minalVm['columns']);

        // 4. Home Dashboard Social Media Agent card omits Influencers
        $dashResp = $this->actingAs($this->admin)->get(route('dashboard'))->assertOk();
        $dashMinal = collect($dashResp->viewData('teamScorecards'))->firstWhere('key', 'sm_agent_' . $this->minal->id);
        $this->assertNotNull($dashMinal);
        $this->assertSame(['Inbound Queries', 'DM & Comment SLA'], array_column($dashMinal['kpis'], 'label'));

        // 5. Social Media Management Hub shows 2 cards only; all retired Influencer routes return 404
        $smmHub = $this->actingAs($this->admin)
            ->get(route('marketing.social-media-management.index', ['month' => $month]))
            ->assertOk()
            ->assertSee('DM &amp; Comment Management', false)
            ->assertSee('Qualified Inbound Queries')
            ->assertDontSee('Influencer Collaborations');
        $this->assertSame(2, substr_count($smmHub->getContent(), 'sm-ws-card"'));

        foreach ([
            '/kpis/social-media-kpis/influencers',
            '/marketing/social-media-management/influencers',
            '/marketing/social-media-management/influencers/create',
            '/marketing/content/influencers',
            '/marketing/social-media-kpis/influencers',
        ] as $retiredUrl) {
            $this->actingAs($this->admin)->get($retiredUrl)->assertNotFound();
            $this->actingAs($this->minal)->get($retiredUrl)->assertNotFound();
        }

        // 6. EA Telemetry & CrmOperationalBible match Minal's 2-pillar 60/40 scorecard with zero Influencer references
        $rosterSvc = app(EaRosterAndKpiTelemetryService::class);
        $agentKpi = $rosterSvc->roleKpiStructure('social_media_agent');
        $this->assertSame(['Qualified Inbound Queries', 'DM & Comment Management SLA'], array_column($agentKpi['metrics'], 'name'));
        $this->assertSame(['60%', '40%'], array_column($agentKpi['metrics'], 'weight'));

        $bible = app(CrmOperationalBible::class);
        foreach ([$bible->forExecutivePrompt(), $bible->forVoicePrompt(), $bible->meetStreamSystemPrompt(), $bible->forRoutineClassificationPrompt()] as $prompt) {
            $this->assertStringNotContainsString('Influencer Collaborations', $prompt);
            $this->assertStringNotContainsString('Influencer approvals', $prompt);
        }
        $this->assertStringContainsString('60% Qualified Inbound Queries + 40% DM & Comment Management SLA', $bible->forExecutivePrompt());
    }

    public function test_laden_complaints_kpi_removed_and_ownership_map_splits_complaints_and_branch_scheduling(): void
    {
        $month = '2026-12';

        // Seed an open branch complaint at Old Airport — must impact Ahana, NOT Laden
        StaffComplaint::create([
            'complaint_date' => '2026-12-15',
            'branch' => 'old_airport',
            'customer_name' => 'Open Complaint Client',
            'customer_phone' => '+97455920001',
            'category' => 'Service Quality',
            'description' => 'Needs corrective action from branch manager.',
            'what_happened' => 'Client reported uneven color.',
            'is_staff_mistake' => null,
            'resolved_at' => null,
        ]);

        // 1. /kpis scorecard: Laden has strictly 3 KPIs (33.3% each) and NO Complaints KPI
        $hubResp = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $month]))
            ->assertOk()
            ->assertDontSee('Complaint Resolution SLA');

        $sc = $hubResp->viewData('scorecard');
        $this->assertSame(3, $sc['laden']['total_kpis_count']);
        $this->assertArrayNotHasKey('complaint_sla_pct', $sc['laden']);
        $this->assertSame(1, $sc['ahana']['open_complaints_count']);
        $this->assertFalse($sc['ahana']['complaint_passing']);

        $ladenVm = $hubResp->viewData('scorecardViewModels')['laden'];
        $this->assertCount(3, $ladenVm['cards']);
        $this->assertSame(['Daily Booking Quota', 'Agent Chat Quality', 'Lead Conversion Rate'], array_column($ladenVm['cards'], 'label'));

        // 2. Ownership Map single source of truth across Telemetry, Bible, and /kpis Ownership Map UI
        $ladenComplaintItem = 'Customer Complaints Logging: Fill out the What Happened section accurately for every logged customer complaint.';
        $mgrComplaintItem = "Customer Complaints Resolution: Fill out Corrective Action to Be Taken and Manager's Feedback for every customer complaint at their branch.";
        $mgrSchedulingItem = 'Salon Staff Scheduling & Leave Management (Branch Staff Only): Assign weekly shift timings, off days, and sick leave updates in the CRM for Old Airport and Al Wakrah salon staff only (does not apply to remote teams).';

        $rosterSvc = app(EaRosterAndKpiTelemetryService::class);
        $map = $rosterSvc->nonKpiOperationalOwnershipMap();

        $this->assertContains($ladenComplaintItem, $map['sales_coordinator']['responsibilities']);
        $this->assertContains($mgrComplaintItem, $map['salon_manager']['responsibilities']);
        $this->assertContains($mgrSchedulingItem, $map['salon_manager']['responsibilities']);

        $this->assertSame(['Team Booking Pulse', 'Agent Chat QA', 'Lead Conversion Rate'], array_column($rosterSvc->roleKpiStructure('sales_coordinator')['metrics'], 'name'));
        $this->assertSame(['33.3%', '33.3%', '33.3%'], array_column($rosterSvc->roleKpiStructure('sales_coordinator')['metrics'], 'weight'));

        // Visible in /kpis Ownership Map view
        $hubResp->assertSee('Customer Complaints Logging:')
            ->assertSee('What Happened')
            ->assertSee('Customer Complaints Resolution:')
            ->assertSee('Corrective Action to Be Taken')
            ->assertSee('Salon Staff Scheduling &amp; Leave Management (Branch Staff Only):', false)
            ->assertSee('does not apply to remote teams');

        // Present across EA prompt channels
        $bible = app(CrmOperationalBible::class);
        foreach ([$bible->forExecutivePrompt(), $bible->forVoicePrompt(), $bible->meetStreamSystemPrompt()] as $prompt) {
            $this->assertStringContainsString('What Happened', $prompt);
            $this->assertStringContainsString('Corrective Action to Be Taken', $prompt);
            $this->assertStringContainsString("Manager's Feedback", $prompt);
            $this->assertStringContainsString('Salon Staff Scheduling & Leave Management', $prompt);
            $this->assertStringContainsString('Branch Staff Only', $prompt);
        }
    }

    public function test_scheduled_shifts_includes_only_branch_salon_staff_excludes_all_remote_team_and_removes_remote_pill(): void
    {
        // Branch salon staff (MUST appear)
        $oaStylist = Staff::create([
            'name' => 'Mariam OA Stylist',
            'branch' => 'old_airport',
            'is_remote' => false,
            'bookable' => true,
        ]);
        $wkStylist = Staff::create([
            'name' => 'Sara WK Stylist',
            'branch' => 'wakrah',
            'is_remote' => false,
            'bookable' => true,
        ]);
        $bothStylist = Staff::create([
            'name' => 'Hana Both Stylist',
            'branch' => 'both',
            'is_remote' => false,
            'bookable' => true,
        ]);

        // All 7 remote team members (MUST be excluded from Scheduled Shifts & modal picker —
        // even if a legacy staff record still has branch='old_airport' and is_remote=false!)
        $remoteTeam = [
            ['name' => 'Arbab Ops', 'role' => 'ops_lead', 'branch' => null, 'is_remote' => true],
            ['name' => 'Areeba Chat', 'role' => 'agent', 'branch' => null, 'is_remote' => true],
            ['name' => 'Ayan Ads', 'role' => 'marketing_specialist', 'branch' => 'remote', 'is_remote' => true],
            ['name' => 'Laden Coordinator', 'role' => 'sales_coordinator', 'branch' => 'old_airport', 'is_remote' => false],
            ['name' => 'Minal Social', 'role' => 'social_media_agent', 'branch' => null, 'is_remote' => true],
            ['name' => 'Zoya Chat', 'role' => 'agent', 'branch' => null, 'is_remote' => true],
            ['name' => 'Shaukat Legal', 'role' => 'legal_team', 'branch' => 'wakrah', 'is_remote' => false],
        ];

        foreach ($remoteTeam as $idx => $rt) {
            $u = User::factory()->create([
                'name' => $rt['name'],
                'email' => "remote.shift.{$idx}@laleen.qa",
                'role' => $rt['role'],
                'is_active' => true,
            ]);
            Staff::create([
                'user_id' => $u->id,
                'name' => $rt['name'],
                'branch' => $rt['branch'],
                'is_remote' => $rt['is_remote'],
                'bookable' => false,
            ]);
        }

        // 1. Staff Management -> Shifts & Ops Actions -> Scheduled Shifts (`/staffs?tab=shifts`)
        $shiftsHtml = $this->actingAs($this->admin)
            ->get(route('staffs.index', ['tab' => 'shifts']))
            ->assertOk()
            ->getContent();

        // Filter bar: ONLY All Locations, Old Airport, Al Wakrah, Both Branches — ZERO Remote filter pill
        preg_match('/<div[^>]*aria-label="Branch Shift Selector"[^>]*>.*?<\/div>/s', $shiftsHtml, $filterBar);
        $this->assertNotEmpty($filterBar[0] ?? '');
        $this->assertStringContainsString('All Locations', $filterBar[0]);
        $this->assertStringContainsString('Old Airport', $filterBar[0]);
        $this->assertStringContainsString('Al Wakrah', $filterBar[0]);
        $this->assertStringContainsString('Both Branches', $filterBar[0]);
        $this->assertStringNotContainsString('Remote', $filterBar[0]);
        $this->assertStringNotContainsString('shift_branch=remote', $filterBar[0]);

        // Roster table & modal picker: include branch salon staff, exclude ALL 7 remote team members
        preg_match('/<table class="roster-table">.*?<\/table>/s', $shiftsHtml, $rosterTable);
        preg_match('/<select[^>]*id="shiftStaffPicker"[^>]*>.*?<\/select>/s', $shiftsHtml, $staffPicker);
        $this->assertNotEmpty($rosterTable[0] ?? '');
        $this->assertNotEmpty($staffPicker[0] ?? '');

        foreach (['Ahana', 'Rhea', $oaStylist->name, $wkStylist->name, $bothStylist->name] as $branchName) {
            $this->assertStringContainsString($branchName, $rosterTable[0]);
            $this->assertStringContainsString($branchName, $staffPicker[0]);
        }

        foreach ($remoteTeam as $rt) {
            $this->assertStringNotContainsString($rt['name'], $rosterTable[0], "Remote staff {$rt['name']} leaked into Scheduled Shifts table");
            $this->assertStringNotContainsString($rt['name'], $staffPicker[0], "Remote staff {$rt['name']} leaked into Shift modal picker");
        }

        // Old Airport filter includes Old Airport + Both, excludes Al Wakrah & all remote staff
        $oaHtml = $this->actingAs($this->admin)
            ->get(route('staffs.index', ['tab' => 'shifts', 'shift_branch' => 'old_airport']))
            ->assertOk()
            ->getContent();
        preg_match('/<table class="roster-table">.*?<\/table>/s', $oaHtml, $oaRoster);
        $this->assertStringContainsString($oaStylist->name, $oaRoster[0]);
        $this->assertStringContainsString($bothStylist->name, $oaRoster[0]);
        $this->assertStringNotContainsString($wkStylist->name, $oaRoster[0]);
        $this->assertStringNotContainsString('Laden Coordinator', $oaRoster[0]);

        // Passing legacy ?shift_branch=remote still excludes all remote staff
        $remoteAttemptHtml = $this->actingAs($this->admin)
            ->get(route('staffs.index', ['tab' => 'shifts', 'shift_branch' => 'remote']))
            ->assertOk()
            ->getContent();
        preg_match('/<table class="roster-table">.*?<\/table>/s', $remoteAttemptHtml, $remoteAttemptRoster);
        foreach ($remoteTeam as $rt) {
            $this->assertStringNotContainsString($rt['name'], $remoteAttemptRoster[0]);
        }

        // 2. Standalone `/shifts` route mirrors identical branch-only salon staff scoping
        $standaloneHtml = $this->actingAs($this->admin)
            ->get(route('shifts.index'))
            ->assertOk()
            ->getContent();

        preg_match('/<table class="roster-table">.*?<\/table>/s', $standaloneHtml, $standaloneRoster);
        preg_match('/<select[^>]*id="shiftStaffPicker"[^>]*>.*?<\/select>/s', $standaloneHtml, $standalonePicker);
        $this->assertNotEmpty($standaloneRoster[0] ?? '');
        $this->assertNotEmpty($standalonePicker[0] ?? '');

        foreach (['Ahana', 'Rhea', $oaStylist->name, $wkStylist->name, $bothStylist->name] as $branchName) {
            $this->assertStringContainsString($branchName, $standaloneRoster[0]);
            $this->assertStringContainsString($branchName, $standalonePicker[0]);
        }
        foreach ($remoteTeam as $rt) {
            $this->assertStringNotContainsString($rt['name'], $standaloneRoster[0]);
            $this->assertStringNotContainsString($rt['name'], $standalonePicker[0]);
        }
    }
}
