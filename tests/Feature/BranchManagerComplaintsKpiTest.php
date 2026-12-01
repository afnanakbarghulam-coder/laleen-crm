<?php

namespace Tests\Feature;

use App\Models\BranchEvaluation;
use App\Models\KpiStaffEvaluation;
use App\Models\Staff;
use App\Models\StaffComplaint;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BranchManagerComplaintsKpiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $ahanaUser;
    private Staff $ahanaStaff;
    private User $rheaUser;
    private Staff $rheaStaff;
    private Staff $oaStylist;
    private Staff $wkStylist;

    protected function setUp(): void
    {
        parent::setUp();

        // Day 10 of December 2026 (Thursday, 1 Monday elapsed on Dec 7)
        Carbon::setTestNow(Carbon::parse('2026-12-10 14:00:00', 'Asia/Qatar'));

        $this->admin = User::factory()->create([
            'name' => 'Afnan Admin',
            'email' => 'admin.branchcmp@laleen.qa',
            'role' => 'admin',
            'is_active' => true,
            'permissions' => User::defaultPermissionsForRole('admin'),
        ]);

        $this->ahanaUser = User::factory()->create([
            'name' => 'Ahana Sharma',
            'email' => 'ahana.branchcmp@laleen.qa',
            'role' => 'salon_manager',
            'is_active' => true,
            'permissions' => User::defaultPermissionsForRole('salon_manager'),
        ]);
        $this->ahanaStaff = Staff::create([
            'name' => 'Ahana Sharma',
            'branch' => 'old_airport',
            'is_remote' => false,
            'bookable' => false,
            'user_id' => $this->ahanaUser->id,
        ]);

        $this->rheaUser = User::factory()->create([
            'name' => 'Rhea Jacob',
            'email' => 'rhea.branchcmp@laleen.qa',
            'role' => 'salon_manager',
            'is_active' => true,
            'permissions' => User::defaultPermissionsForRole('salon_manager'),
        ]);
        $this->rheaStaff = Staff::create([
            'name' => 'Rhea Jacob',
            'branch' => 'wakrah',
            'is_remote' => false,
            'bookable' => false,
            'user_id' => $this->rheaUser->id,
        ]);

        $this->oaStylist = Staff::create([
            'name' => 'OA Stylist',
            'branch' => 'old_airport',
            'bookable' => true,
            'start_date' => '2026-01-01',
        ]);
        $this->wkStylist = Staff::create([
            'name' => 'WK Stylist',
            'branch' => 'wakrah',
            'bookable' => true,
            'start_date' => '2026-01-01',
        ]);

        // Seed 100% Staff Evals + 100% Branch Audit attainment for both managers so Branch Complaints impact is isolated
        foreach ([[$this->oaStylist, 'old_airport'], [$this->wkStylist, 'wakrah']] as [$stylist, $branch]) {
            KpiStaffEvaluation::create([
                'staff_id' => $stylist->id,
                'evaluator_id' => $this->admin->id,
                'branch' => $branch,
                'evaluation_date' => '2026-12-07',
                'score_cleanliness' => 5,
                'score_dress_code' => 5,
                'score_attitude' => 5,
                'score_sales' => 5,
                'score_teamwork' => 5,
                'score_communication' => 5,
                'overall_average' => 5.00,
            ]);
        }

        foreach (['old_airport' => 'Ahana', 'wakrah' => 'Rhea'] as $branch => $mgr) {
            BranchEvaluation::create([
                'branch' => $branch,
                'manager' => $mgr,
                'evaluation_date' => '2026-12-08',
                'answers' => [],
                'total_score' => 120,
                'percentage' => 92.0,
                'grade' => 'Excellent',
                'created_by' => $this->admin->id,
            ]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_branch_complaints_kpi_is_strictly_branch_isolated_rolls_up_to_3_kpis_and_excludes_branch_managers_from_ops_lead(): void
    {
        $month = '2026-12';

        // 0. Clean state (0 complaints in both branches) -> both managers show 3 / 3 KPIs PASSING, 100% · 0 Open
        $cleanResp = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $month]))
            ->assertOk()
            ->assertSee('3 / 3 KPIs PASSING')
            ->assertSee('0 Open Complaints')
            ->assertSee('Branch Complaints');

        $cleanSc = $cleanResp->viewData('scorecard');
        $this->assertSame(3, $cleanSc['ahana']['total_kpis_count']);
        $this->assertSame(3, $cleanSc['ahana']['passing_kpis_count']);
        $this->assertSame(100.0, (float) $cleanSc['ahana']['complaint_sla_pct']);
        $this->assertTrue($cleanSc['ahana']['complaint_passing']);
        $this->assertSame(100.0, (float) $cleanSc['ahana']['overall_score_pct']);

        $this->assertSame(3, $cleanSc['rhea']['total_kpis_count']);
        $this->assertSame(3, $cleanSc['rhea']['passing_kpis_count']);
        $this->assertSame(100.0, (float) $cleanSc['rhea']['complaint_sla_pct']);
        $this->assertTrue($cleanSc['rhea']['complaint_passing']);
        $this->assertSame(100.0, (float) $cleanSc['rhea']['overall_score_pct']);

        // 1. Seed 1 OPEN Old Airport complaint (only 4h old -> STILL prevents Ahana's Branch Complaints from passing!)
        $oaComplaint = StaffComplaint::create([
            'complaint_date' => '2026-12-10',
            'complaint_time' => '10:00:00',
            'branch' => 'old_airport',
            'customer_name' => 'Old Airport Guest',
            'customer_phone' => '+97455810001',
            'category' => 'Service Quality',
            'description' => 'Hair styling issue at Old Airport',
            'is_staff_mistake' => null,
            'resolved_at' => null,
        ]);
        $oaComplaint->forceFill(['created_at' => Carbon::parse('2026-12-10 10:00:00', 'Asia/Qatar')])->saveQuietly();

        $res = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $month]))
            ->assertOk()
            ->assertSee('2 / 3 KPIs PASSING')
            ->assertSee('3 / 3 KPIs PASSING')
            ->assertSee('1 Open Complaint')
            ->assertSee('0 Open Complaints');

        $sc = $res->viewData('scorecard');
        $vms = $res->viewData('scorecardViewModels');

        // Ahana (Old Airport) is penalized: 0% Branch Complaints SLA, 2/3 passing, 66.7% overall
        $this->assertSame(1, $sc['ahana']['total_complaints_count']);
        $this->assertSame(1, $sc['ahana']['open_complaints_count']);
        $this->assertSame(0.0, (float) $sc['ahana']['complaint_sla_pct']);
        $this->assertFalse($sc['ahana']['complaint_passing']);
        $this->assertSame(2, $sc['ahana']['passing_kpis_count']);
        $this->assertSame(3, $sc['ahana']['total_kpis_count']);
        $this->assertSame(66.7, (float) $sc['ahana']['overall_score_pct']);
        $this->assertContains('Branch Complaints', array_column($vms['ahana']['cards'], 'label'));

        // Rhea (Wakrah) is 100% UNAFFECTED by Old Airport's complaint!
        $this->assertSame(0, $sc['rhea']['total_complaints_count']);
        $this->assertSame(0, $sc['rhea']['open_complaints_count']);
        $this->assertSame(100.0, (float) $sc['rhea']['complaint_sla_pct']);
        $this->assertTrue($sc['rhea']['complaint_passing']);
        $this->assertSame(3, $sc['rhea']['passing_kpis_count']);
        $this->assertSame(3, $sc['rhea']['total_kpis_count']);
        $this->assertSame(100.0, (float) $sc['rhea']['overall_score_pct']);

        // Ops Lead Isolation: Branch Managers MUST NOT appear inside Ops Lead's Remote Teams roll-up
        $arbabTeamKeys = array_column($sc['arbab']['remote_teams'], 'owner_key');
        $this->assertNotContains('ahana', $arbabTeamKeys);
        $this->assertNotContains('rhea', $arbabTeamKeys);

        // Filtered Complaints page respects complaints_branch strictly
        $this->actingAs($this->admin)
            ->get(route('staffs.index', ['tab' => 'complaints', 'complaints_branch' => 'old_airport']))
            ->assertOk()
            ->assertSee('Old Airport Guest');

        $this->actingAs($this->admin)
            ->get(route('staffs.index', ['tab' => 'complaints', 'complaints_branch' => 'wakrah']))
            ->assertOk()
            ->assertDontSee('Old Airport Guest');
    }

    public function test_branch_complaints_carries_over_unresolved_prior_month_wakrah_complaint_until_resolved_across_hub_portal_and_dashboard(): void
    {
        $month = '2026-12';

        // 1. Prior-month (Nov) Wakrah complaint ALREADY RESOLVED in Nov -> MUST NOT carry over into Dec
        $oldResolvedWk = StaffComplaint::create([
            'complaint_date' => '2026-11-18',
            'complaint_time' => '10:00:00',
            'branch' => 'wakrah',
            'customer_name' => 'Nov Resolved Wakrah Guest',
            'customer_phone' => '+97455820001',
            'category' => 'Wait Time',
            'description' => 'Resolved in November',
            'is_staff_mistake' => false,
            'resolved_at' => Carbon::parse('2026-11-19 10:00:00', 'Asia/Qatar'),
        ]);
        $oldResolvedWk->forceFill(['created_at' => Carbon::parse('2026-11-18 10:00:00', 'Asia/Qatar')])->saveQuietly();

        // 2. Prior-month (Nov 29) Wakrah complaint STILL UNRESOLVED -> MUST carry over into Dec for Rhea ONLY!
        $carriedWk = StaffComplaint::create([
            'complaint_date' => '2026-11-29',
            'complaint_time' => '12:00:00',
            'branch' => 'wakrah',
            'customer_name' => 'Nov Open Wakrah Guest',
            'customer_phone' => '+97455820002',
            'category' => 'Service Quality',
            'description' => 'Still pending manager action from Nov',
            'is_staff_mistake' => null,
            'resolved_at' => null,
        ]);
        $carriedWk->forceFill(['created_at' => Carbon::parse('2026-11-29 12:00:00', 'Asia/Qatar')])->saveQuietly();

        // 3. Current-month (Dec 9) Wakrah complaint resolved within 12h (<= 48h SLA) -> compliant
        $decResolvedWk = StaffComplaint::create([
            'complaint_date' => '2026-12-09',
            'complaint_time' => '10:00:00',
            'branch' => 'wakrah',
            'customer_name' => 'Dec Resolved Wakrah Guest',
            'customer_phone' => '+97455820003',
            'category' => 'Pricing / Billing',
            'description' => 'Quickly resolved at Wakrah',
            'is_staff_mistake' => false,
            'resolved_at' => Carbon::parse('2026-12-09 22:00:00', 'Asia/Qatar'),
        ]);
        $decResolvedWk->forceFill(['created_at' => Carbon::parse('2026-12-09 10:00:00', 'Asia/Qatar')])->saveQuietly();

        // Verify /kpis: Rhea sees 2 total (1 Dec resolved + 1 Nov carried over), 1 Open (1 carried over), 50% SLA, FAILING
        // While Ahana (Old Airport) stays at 0 complaints, 100%, 3/3 Passing!
        $hubFail = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $month]))
            ->assertOk()
            ->assertSee('1 Open (1 carried over)')
            ->assertSee('1 Open Complaint (1 carried over)')
            ->assertSee('2 total · ≤ 48h SLA');

        $scFail = $hubFail->viewData('scorecard');
        $rheaFail = $scFail['rhea'];
        $this->assertSame(2, $rheaFail['total_complaints_count']);
        $this->assertSame(1, $rheaFail['carried_over_complaints_count']);
        $this->assertSame(1, $rheaFail['carried_over_open_complaints_count']);
        $this->assertSame(1, $rheaFail['open_complaints_count']);
        $this->assertSame(50.0, (float) $rheaFail['complaint_sla_pct']);
        $this->assertFalse($rheaFail['complaint_passing']);
        $this->assertSame(2, $rheaFail['passing_kpis_count']);
        $this->assertSame(3, $rheaFail['total_kpis_count']);
        $this->assertSame(round((100.0 + 100.0 + 50.0) / 3, 1), (float) $rheaFail['overall_score_pct']);

        // Ahana stays 100% clean
        $this->assertSame(0, $scFail['ahana']['total_complaints_count']);
        $this->assertTrue($scFail['ahana']['complaint_passing']);
        $this->assertSame(3, $scFail['ahana']['passing_kpis_count']);

        // Verify Rhea's Staff Portal (`/my-profile?tab=performance`) matches 1-to-1
        $portalFail = $this->actingAs($this->rheaUser)
            ->get('/my-profile?tab=performance')
            ->assertOk()
            ->assertSee('Branch Complaints')
            ->assertSee('1 Open (1 carried over)')
            ->assertSee('2/3 Passing')
            ->assertSee(route('staffs.index', [
                'tab' => 'complaints',
                'complaints_branch' => 'wakrah',
                'complaints_to' => '2026-12-10',
            ]));
        $this->assertCount(4, $portalFail->viewData('performanceScorecard')['cards']);

        // Verify Home Dashboard (`/`) reflects Wakrah carried-over complaint on Rhea's card and NOT on Ahana's
        $dashFail = $this->actingAs($this->admin)->get(route('dashboard'))->assertOk();
        $dashCards = collect($dashFail->viewData('teamScorecards'))->keyBy('key');
        $rheaDashCmp = collect($dashCards['rhea']['kpis'])->firstWhere('label', 'Branch Complaints');
        $ahanaDashCmp = collect($dashCards['ahana']['kpis'])->firstWhere('label', 'Branch Complaints');
        $this->assertSame('1 Open (1 carried over)', $rheaDashCmp['value_label']);
        $this->assertFalse($rheaDashCmp['passing']);
        $this->assertSame('0 Open', $ahanaDashCmp['value_label']);
        $this->assertTrue($ahanaDashCmp['passing']);

        // Now resolve the carried-over Wakrah complaint in December (resolved after >48h -> 0 Open, but SLA breach remains visible!)
        $carriedWk->update([
            'is_staff_mistake' => true,
            'resolved_at' => Carbon::parse('2026-12-10 13:00:00', 'Asia/Qatar'),
        ]);

        $hubAfterBreach = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $month]))
            ->assertOk();
        $rheaAfterBreach = $hubAfterBreach->viewData('scorecard')['rhea'];
        $this->assertSame(0, $rheaAfterBreach['open_complaints_count']);
        $this->assertSame(0, $rheaAfterBreach['carried_over_open_complaints_count']);
        $this->assertSame(1, $rheaAfterBreach['breaching_resolved_count']);
        $this->assertSame(50.0, (float) $rheaAfterBreach['complaint_sla_pct']);
        $this->assertFalse($rheaAfterBreach['complaint_passing'], 'Resolved >48h complaint must still fail SLA');

        // Also verify a Nov 30 complaint resolved within 48h on Dec 1 flips Rhea to 100% Passing!
        $carriedWk->forceFill([
            'complaint_date' => '2026-11-30',
            'complaint_time' => '18:00:00',
            'created_at' => Carbon::parse('2026-11-30 18:00:00', 'Asia/Qatar'),
            'resolved_at' => Carbon::parse('2026-12-01 12:00:00', 'Asia/Qatar'),
        ])->saveQuietly();

        $hubPass = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $month]))
            ->assertOk();
        $rheaPass = $hubPass->viewData('scorecard')['rhea'];
        $this->assertSame(2, $rheaPass['total_complaints_count']);
        $this->assertSame(0, $rheaPass['open_complaints_count']);
        $this->assertSame(2, $rheaPass['resolved_within_48h_count']);
        $this->assertSame(100.0, (float) $rheaPass['complaint_sla_pct']);
        $this->assertTrue($rheaPass['complaint_passing']);
        $this->assertSame(3, $rheaPass['passing_kpis_count']);
        $this->assertSame(3, $rheaPass['total_kpis_count']);
        $this->assertSame(100.0, (float) $rheaPass['overall_score_pct']);
    }
}
