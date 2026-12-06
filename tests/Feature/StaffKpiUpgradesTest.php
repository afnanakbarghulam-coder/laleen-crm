<?php

namespace Tests\Feature;

use App\Models\AdLeadEntry;
use App\Models\Appointment;
use App\Models\KpiChatEvaluation;
use App\Models\Lead;
use App\Models\Service;
use App\Models\SocialContentPlan;
use App\Models\SocialDailyStoryLog;
use App\Models\SocialLateReplyLog;
use App\Models\SocialMediaContentLog;
use App\Models\SocialMediaDmSpotCheck;
use App\Models\SocialMediaDriveAudit;
use App\Models\SocialMediaInfluencerCollab;
use App\Models\SocialMediaKpiSetting;
use App\Models\Staff;
use App\Models\StaffComplaint;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StaffKpiUpgradesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $ayanUser;
    private Staff $ayanStaff;
    private User $ladenUser;
    private Staff $ladenStaff;
    private User $opsLeadUser;
    private Staff $opsLeadStaff;
    private User $editorUser;
    private User $socialAgentUser;
    private User $chatAgentUser;
    private Staff $stylist;
    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        // Day 1 of December 2026 — ideal boundary date to test prior-month complaint carry-over & clean MTD targets
        Carbon::setTestNow(Carbon::parse('2026-12-01 14:00:00', 'Asia/Qatar'));

        $this->admin = User::factory()->create([
            'name' => 'Afnan Admin',
            'email' => 'admin.upgrades@laleen.qa',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->ayanUser = User::factory()->create([
            'name' => 'Ayan Malik',
            'email' => 'ayan.upgrades@laleen.qa',
            'role' => 'marketing_specialist',
            'permissions' => User::defaultPermissionsForRole('marketing_specialist'),
            'is_active' => true,
        ]);
        $this->ayanStaff = Staff::create([
            'name' => 'Ayan Malik',
            'branch' => null,
            'is_remote' => true,
            'bookable' => false,
            'user_id' => $this->ayanUser->id,
        ]);

        $this->ladenUser = User::factory()->create([
            'name' => 'Laden Khan',
            'email' => 'laden.upgrades@laleen.qa',
            'role' => 'sales_coordinator',
            'permissions' => User::defaultPermissionsForRole('sales_coordinator'),
            'is_active' => true,
        ]);
        $this->ladenStaff = Staff::create([
            'name' => 'Laden Khan',
            'branch' => null,
            'is_remote' => true,
            'bookable' => false,
            'user_id' => $this->ladenUser->id,
        ]);

        $this->opsLeadUser = User::factory()->create([
            'name' => 'Arbab Kashif',
            'email' => 'arbab.upgrades@laleen.qa',
            'role' => 'ops_lead',
            'permissions' => User::defaultPermissionsForRole('ops_lead'),
            'is_active' => true,
        ]);
        $this->opsLeadStaff = Staff::create([
            'name' => 'Arbab Kashif',
            'branch' => null,
            'is_remote' => true,
            'bookable' => false,
            'user_id' => $this->opsLeadUser->id,
        ]);

        $this->editorUser = User::factory()->create([
            'name' => 'Maya Al-Mansoor',
            'email' => 'maya.upgrades@laleen.qa',
            'role' => 'social_media_editor',
            'permissions' => User::defaultPermissionsForRole('social_media_editor'),
            'is_active' => true,
        ]);

        $this->socialAgentUser = User::factory()->create([
            'name' => 'Laila Al-Kuwari',
            'email' => 'laila.upgrades@laleen.qa',
            'role' => 'social_media_agent',
            'permissions' => User::defaultPermissionsForRole('social_media_agent'),
            'is_active' => true,
        ]);

        $this->chatAgentUser = User::factory()->create([
            'name' => 'Areeba Agent',
            'email' => 'areeba.upgrades@laleen.qa',
            'role' => 'agent',
            'permissions' => User::defaultPermissionsForRole('agent'),
            'is_active' => true,
        ]);

        $this->stylist = Staff::create([
            'name' => 'Nadia Stylist',
            'branch' => 'old_airport',
            'is_remote' => false,
            'bookable' => true,
        ]);

        $this->service = Service::create([
            'name' => 'Signature Blowdry',
            'price' => 180,
            'duration' => 60,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_ayan_scorecard_evaluates_strictly_three_paid_ads_kpis_without_content_social_sla_oversight(): void
    {
        $month = '2026-12';
        $today = '2026-12-01';

        // Day 1 of 31-day Dec: MTD branch target = round(15000 / 31 * 1) = 484 QAR
        // Seed Old Airport = 600 QAR (100% PASS), Wakrah = 242 QAR (50% FAIL), 2/4 leads booked = 50% conv (100% PASS)
        AdLeadEntry::create([
            'date' => $today,
            'phone' => '55110001',
            'branch' => 'old_airport',
            'category' => 'Hair',
            'ticket_amount' => 600,
            'old_airport_amount' => 600,
            'booked' => true,
        ]);
        AdLeadEntry::create([
            'date' => $today,
            'phone' => '55110002',
            'branch' => 'wakrah',
            'category' => 'Nails',
            'ticket_amount' => 242,
            'wakrah_amount' => 242,
            'booked' => true,
        ]);
        AdLeadEntry::create([
            'date' => $today,
            'phone' => '55110003',
            'branch' => 'old_airport',
            'category' => 'Hair',
            'ticket_amount' => 0,
            'booked' => false,
        ]);
        AdLeadEntry::create([
            'date' => $today,
            'phone' => '55110004',
            'branch' => 'wakrah',
            'category' => 'Nails',
            'ticket_amount' => 0,
            'booked' => false,
        ]);

        // Log a late social reply breach — MUST NOT impact Ayan's Paid Ads score at all!
        SocialLateReplyLog::create([
            'incident_at' => Carbon::parse('2026-12-01 11:00:00', 'Asia/Qatar'),
            'notes' => 'Delayed IG reply — should not affect Ayan',
            'logged_by' => $this->admin->id,
        ]);

        // 1. Executive KPI Hub (`/kpis`)
        $hubResp = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $month]))
            ->assertOk()
            ->assertDontSee('Content &amp; Social SLA Oversight', false)
            ->assertDontSee('Content & Social SLA Oversight');

        $scorecard = $hubResp->viewData('scorecard');
        $ayan = $scorecard['ayan'];
        $this->assertSame(3, $ayan['total_kpis_count']);
        $this->assertSame(2, $ayan['passing_kpis_count']);
        $this->assertFalse($ayan['is_passing_all']);
        $this->assertArrayNotHasKey('social_oversight_pct', $ayan);
        $this->assertArrayNotHasKey('social_oversight_passing', $ayan);
        // (100.0 + 50.0 + 100.0) / 3 = 83.3%
        $this->assertSame(83.3, (float) $ayan['overall_score_pct']);

        $ayanVm = $hubResp->viewData('scorecardViewModels')['ayan'];
        $this->assertSame('Marketing & Ads Lead — 3 Executive KPIs', $ayanVm['role_subtitle']);
        $this->assertSame('83.3% Overall (2/3 Passing)', $ayanVm['overall_badge']);
        $this->assertCount(3, $ayanVm['cards']);
        $this->assertSame([
            'Old Airport Ad Revenue',
            'Wakrah Ad Revenue',
            'Ad Booking Conversion',
        ], array_column($ayanVm['cards'], 'label'));

        // 2. Staff Portal (`/my-profile?tab=performance`) matches 1-to-1
        $portalResp = $this->actingAs($this->ayanUser)
            ->get('/my-profile?tab=performance')
            ->assertOk()
            ->assertSee('3 Executive KPIs')
            ->assertSee('83.3% Overall (2/3 Passing)')
            ->assertDontSee('Content &amp; Social SLA Oversight', false);
        $portalVm = $portalResp->viewData('performanceScorecard');
        $this->assertCount(3, $portalVm['cards']);
        $this->assertSame(array_column($ayanVm['cards'], 'label'), array_column($portalVm['cards'], 'label'));

        // 3. Home Dashboard (`/`) also shows strictly 3 Paid Ads KPIs with zero Funnel Pace / Sana blending
        $dashResp = $this->actingAs($this->admin)->get(route('dashboard'))->assertOk();
        $dashAyan = collect($dashResp->viewData('teamScorecards'))->firstWhere('key', 'ayan');
        $this->assertNotNull($dashAyan);
        $this->assertSame(['Old Airport Ads', 'Wakrah Ads', 'Ad Conversion'], array_column($dashAyan['kpis'], 'label'));
    }

    public function test_laden_complaint_resolution_sla_carries_over_unresolved_prior_month_complaints_until_resolved(): void
    {
        $decMonth = '2026-12';

        // 1. Seed a complaint from NOVEMBER 2026 that was ALREADY resolved in November -> MUST NOT carry over to December
        $novClosed = StaffComplaint::create([
            'complaint_date' => '2026-11-18',
            'complaint_time' => '10:00:00',
            'branch' => 'old_airport',
            'customer_name' => 'Closed Nov Client',
            'customer_phone' => '+97455200001',
            'category' => 'Wait Time',
            'description' => 'Resolved within 4 hours in November.',
            'is_staff_mistake' => false,
            'resolved_at' => Carbon::parse('2026-11-18 14:00:00', 'Asia/Qatar'),
        ]);
        $novClosed->forceFill(['created_at' => Carbon::parse('2026-11-18 10:00:00', 'Asia/Qatar')])->saveQuietly();

        // 2. Seed a complaint from NOVEMBER 27 that is STILL UNRESOLVED (`resolved_at = null`, `is_staff_mistake = null`)
        $novCarriedOpen = StaffComplaint::create([
            'complaint_date' => '2026-11-27',
            'complaint_time' => '12:00:00',
            'branch' => 'wakrah',
            'customer_name' => 'Unresolved Nov Carryover Client',
            'customer_phone' => '+97455200002',
            'category' => 'Service Quality',
            'description' => 'Still pending follow-up on Dec 1.',
            'is_staff_mistake' => null,
            'resolved_at' => null,
        ]);
        $novCarriedOpen->forceFill(['created_at' => Carbon::parse('2026-11-27 12:00:00', 'Asia/Qatar')])->saveQuietly();

        // Check December 2026 scorecard with ZERO December complaints:
        // Carried-over unresolved Nov complaint MUST appear as 1 Open (1 carried over), SLA = 0%, NOT 100% · 0 Open!
        $decResp = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $decMonth]))
            ->assertOk();

        $laden = $decResp->viewData('scorecard')['laden'];
        $this->assertSame(1, $laden['total_complaints_count']);
        $this->assertSame(1, $laden['carried_over_complaints_count']);
        $this->assertSame(1, $laden['carried_over_open_complaints_count']);
        $this->assertSame(1, $laden['open_complaints_count']);
        $this->assertSame(1, $laden['breaching_open_count']);
        $this->assertSame(0.0, (float) $laden['complaint_sla_pct']);
        $this->assertFalse($laden['complaint_passing']);

        $ladenVm = $decResp->viewData('scorecardViewModels')['laden'];
        $cmpCard = collect($ladenVm['cards'])->firstWhere('label', 'Complaint Resolution SLA');
        $this->assertSame('0%', $cmpCard['hero_main']);
        $this->assertSame('1 Open (1 carried over)', $cmpCard['delta_segments'][0]['text']);

        // Portal view matches identically
        $this->actingAs($this->ladenUser)
            ->get('/my-profile?tab=performance')
            ->assertOk()
            ->assertSee('1 Open (1 carried over)');

        // 3. Add a fresh December complaint resolved within 48h -> 2 total (1 compliant + 1 carried-over open = 50%, still failing)
        $decResolved = StaffComplaint::create([
            'complaint_date' => '2026-12-01',
            'complaint_time' => '09:00:00',
            'branch' => 'old_airport',
            'customer_name' => 'Quick Dec Client',
            'customer_phone' => '+97455200003',
            'category' => 'Wait Time',
            'description' => 'Resolved in 2 hours.',
            'is_staff_mistake' => false,
            'resolved_at' => Carbon::parse('2026-12-01 11:00:00', 'Asia/Qatar'),
        ]);
        $decResolved->forceFill(['created_at' => Carbon::parse('2026-12-01 09:00:00', 'Asia/Qatar')])->saveQuietly();

        $midLaden = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $decMonth]))
            ->viewData('scorecard')['laden'];
        $this->assertSame(2, $midLaden['total_complaints_count']);
        $this->assertSame(1, $midLaden['open_complaints_count']);
        $this->assertSame(1, $midLaden['carried_over_open_complaints_count']);
        $this->assertSame(50.0, (float) $midLaden['complaint_sla_pct']);
        $this->assertFalse($midLaden['complaint_passing']);

        // 4. Resolve a carried-over complaint from Nov 30 (created 20h ago) within 48h on Dec 1 -> open count drops to 0 & passes!
        $novCarriedOpen->delete();
        $novRecent = StaffComplaint::create([
            'complaint_date' => '2026-11-30',
            'complaint_time' => '18:00:00',
            'branch' => 'wakrah',
            'customer_name' => 'Nov 30 Evening Client',
            'customer_phone' => '+97455200004',
            'category' => 'Service Quality',
            'description' => 'Logged evening of Nov 30.',
            'is_staff_mistake' => null,
            'resolved_at' => null,
        ]);
        $novRecent->forceFill(['created_at' => Carbon::parse('2026-11-30 18:00:00', 'Asia/Qatar')])->saveQuietly();

        // Still open on Dec 1 -> carried over open prevents passing until resolved!
        $stillOpenLaden = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $decMonth]))
            ->viewData('scorecard')['laden'];
        $this->assertSame(1, $stillOpenLaden['carried_over_open_complaints_count']);
        $this->assertFalse($stillOpenLaden['complaint_passing']);

        // Resolve it on Dec 1 at 13:00 (19 hours total <= 48h SLA) -> 0 Open & 100% SLA Passing!
        $novRecent->update([
            'is_staff_mistake' => false,
            'resolved_at' => Carbon::parse('2026-12-01 13:00:00', 'Asia/Qatar'),
        ]);

        $resolvedLaden = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $decMonth]))
            ->viewData('scorecard')['laden'];
        $this->assertSame(0, $resolvedLaden['open_complaints_count']);
        $this->assertSame(0, $resolvedLaden['carried_over_open_complaints_count']);
        $this->assertSame(2, $resolvedLaden['resolved_within_48h_count']);
        $this->assertSame(100.0, (float) $resolvedLaden['complaint_sla_pct']);
        $this->assertTrue($resolvedLaden['complaint_passing']);
    }

    public function test_ops_lead_remote_team_kpi_attainment_rolls_up_all_four_remote_teams_with_strict_pass_rule(): void
    {
        $month = '2026-12';
        $today = '2026-12-01';

        // Configure shared Social Media KPI settings for December 2026
        SocialMediaKpiSetting::create([
            'month_key' => $month,
            'user_id' => null,
            'min_offer_stories_per_day' => 2,
            'inbound_queries_target' => 20,
            'influencers_per_branch_target' => 2,
            'is_baseline_month' => false,
            'employment_stage' => SocialMediaKpiSetting::STAGE_CONFIRMED,
            'updated_by' => $this->admin->id,
        ]);

        // --- TEAM 1: Ayan (Marketing & Ads Lead) -> PASSING (3/3 Paid Ads KPIs = 100%) ---
        AdLeadEntry::create([
            'date' => $today,
            'phone' => '55300001',
            'branch' => 'old_airport',
            'category' => 'Hair',
            'ticket_amount' => 1000,
            'old_airport_amount' => 1000,
            'booked' => true,
        ]);
        AdLeadEntry::create([
            'date' => $today,
            'phone' => '55300002',
            'branch' => 'wakrah',
            'category' => 'Nails',
            'ticket_amount' => 1000,
            'wakrah_amount' => 1000,
            'booked' => true,
        ]);

        // --- TEAM 2: Laden (Customer Service & Sales Lead) -> 3/4 passing + 1 CARRIED-OVER OPEN COMPLAINT (FAILING!) ---
        // 26 bookings today (meets Day 1 target of 26)
        for ($i = 1; $i <= 26; $i++) {
            $appt = Appointment::create([
                'customer_name' => "Quota Client {$i}",
                'phone' => '+9745531' . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'service_name' => $this->service->name,
                'appointment_datetime' => Carbon::parse('2026-12-02 12:00:00', 'Asia/Qatar'),
                'booking_date' => '2026-12-02',
                'start_time' => '12:00:00',
                'staff_id' => $this->stylist->id,
                'branch' => 'old_airport',
                'booking_agent_id' => $this->chatAgentUser->id,
                'created_by' => $this->chatAgentUser->id,
                'status' => 'confirmed',
                'price' => 180,
            ]);
            $appt->forceFill(['created_at' => Carbon::parse('2026-12-01 10:00:00', 'Asia/Qatar')])->saveQuietly();
        }
        // Chat evaluation >= 85%
        KpiChatEvaluation::create([
            'agent_id' => $this->chatAgentUser->id,
            'evaluator_id' => $this->ladenUser->id,
            'evaluation_date' => $today,
            'answers' => [],
            'total_score' => 92,
            'percentage' => 92.0,
            'grade' => 'Excellent',
        ]);
        // Lead conversion >= 30% (1/2 booked = 50%)
        $bookedLead = Lead::create([
            'phone' => '55320001',
            'customer_name' => 'Dec Booked Lead',
            'category' => 'inquiry',
            'categories' => ['inquiry'],
            'needful_done' => 'booked',
            'assigned_agent_id' => $this->chatAgentUser->id,
        ]);
        $bookedLead->forceFill(['created_at' => Carbon::parse('2026-12-01 09:00:00', 'Asia/Qatar')])->saveQuietly();
        $openLead = Lead::create([
            'phone' => '55320002',
            'customer_name' => 'Dec Open Lead',
            'category' => 'inquiry',
            'categories' => ['inquiry'],
            'needful_done' => null,
            'assigned_agent_id' => $this->chatAgentUser->id,
        ]);
        $openLead->forceFill(['created_at' => Carbon::parse('2026-12-01 09:30:00', 'Asia/Qatar')])->saveQuietly();

        // Carried-over unresolved complaint from Nov 30 -> makes Laden FAIL Complaint Resolution SLA!
        $carriedComplaint = StaffComplaint::create([
            'complaint_date' => '2026-11-30',
            'complaint_time' => '18:00:00',
            'branch' => 'old_airport',
            'customer_name' => 'Carryover Escalation Client',
            'customer_phone' => '+97455330001',
            'category' => 'Service Quality',
            'description' => 'Needs Ops Lead follow-up with CS team.',
            'is_staff_mistake' => null,
            'resolved_at' => null,
        ]);
        $carriedComplaint->forceFill(['created_at' => Carbon::parse('2026-11-30 18:00:00', 'Asia/Qatar')])->saveQuietly();

        // --- TEAM 3: Social Media Editor -> PASSING (100/100 >= 85) ---
        SocialMediaDriveAudit::create([
            'audit_date' => $today,
            'month_key' => $month,
            'specialist_id' => $this->editorUser->id,
            'passed' => true,
            'unfiled_clips_count' => 0,
            'within_48h_sla' => true,
            'checked_by' => $this->admin->id,
        ]);
        SocialContentPlan::create([
            'week_start_date' => '2026-11-30',
            'date' => $today,
            'day_of_week' => 'Tuesday',
            'sort_order' => 0,
            'assigned_user_id' => $this->editorUser->id,
            'focus' => 'Dec Day 1 Reel',
            'format' => 'Reel / Short Video',
            'platforms' => ['instagram', 'tiktok', 'facebook'],
            'proof_url' => 'https://instagram.com/reel/dec1_pass',
            'status' => 'posted',
            'posted_at' => Carbon::parse('2026-12-01 15:00:00', 'Asia/Qatar'),
            'on_time' => true,
        ]);
        SocialDailyStoryLog::create([
            'date' => $today,
            'user_id' => $this->editorUser->id,
            'stories_count' => 4,
            'updated_by' => $this->editorUser->id,
        ]);
        SocialMediaContentLog::create([
            'month_key' => $month,
            'week_start' => '2026-11-30',
            'specialist_id' => $this->editorUser->id,
            'platform' => 'instagram',
            'content_type' => 'offer_graphic',
            'offer_graphics_requested' => 4,
            'offer_graphics_on_time_error_free' => 4,
            'logged_by' => $this->editorUser->id,
        ]);

        // --- TEAM 4: Social Media Agent -> PASSING (100/100 >= 85) ---
        SocialMediaDmSpotCheck::create([
            'check_date' => $today,
            'month_key' => $month,
            'specialist_id' => $this->socialAgentUser->id,
            'platforms_checked' => ['instagram', 'tiktok', 'facebook'],
            'replied_within_15_min' => true,
            'routed_to_whatsapp_100' => true,
            'checked_by' => $this->admin->id,
        ]);
        foreach (['old_airport', 'old_airport', 'wakrah', 'wakrah'] as $idx => $br) {
            SocialMediaInfluencerCollab::create([
                'month_key' => $month,
                'specialist_id' => $this->socialAgentUser->id,
                'branch' => $br,
                'influencer_name' => "Dec Inf {$idx}",
                'platform' => 'instagram',
                'audience_approved_by_management' => true,
                'posted_within_72h_with_link' => true,
                'clean_video_saved_to_drive' => true,
                'approved_by' => $this->admin->id,
                'created_by' => $this->socialAgentUser->id,
            ]);
        }
        $ts = Carbon::parse('2026-12-01 10:00:00', 'Asia/Qatar')->utc()->toDateTimeString();
        $organicRows = [];
        for ($q = 0; $q < 20; $q++) {
            $organicRows[] = [
                'phone' => (string) (55400001 + $q),
                'logged_by_user_id' => $this->socialAgentUser->id,
                'category' => 'inquiry',
                'categories' => json_encode(['inquiry']),
                'source' => 'organic_instagram',
                'inbound_qualification_status' => Lead::INBOUND_QUAL_QUALIFIED,
                'branch' => 'old_airport',
                'service_interest' => json_encode(['General Inquiry']),
                'needful_done' => $q < 10 ? 'booked' : 'yes',
                'created_at' => $ts,
                'updated_at' => $ts,
            ];
        }
        DB::table('leads')->insert($organicRows);

        // =====================================================================
        // STATE 1: 3/4 Remote Teams Passing (Laden failing due to carried-over complaint)
        //          -> Ops Lead MUST be Action Required / NOT Passing!
        // =====================================================================
        $hubFailResp = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $month]))
            ->assertOk()
            ->assertSee('Remote Operations Oversight')
            ->assertSee('Action Required')
            ->assertSee('3/4 Remote Teams Passing')
            ->assertSee('1 Open Complaint (1 carried over)')
            ->assertSee('View Scorecard');

        $arbabFail = $hubFailResp->viewData('scorecard')['arbab'];
        $this->assertSame(3, $arbabFail['teams_passing_count']);
        $this->assertSame(4, $arbabFail['total_remote_teams_count']);
        $this->assertSame(1, $arbabFail['teams_needing_attention_count']);
        $this->assertSame(75.0, (float) $arbabFail['overall_score_pct']);
        $this->assertFalse($arbabFail['is_passing_all']);
        $this->assertSame('Action Required', $arbabFail['status_label']);

        $arbabFailVm = $hubFailResp->viewData('scorecardViewModels')['arbab'];
        $this->assertCount(4, $arbabFailVm['cards']);
        $this->assertSame([
            'Marketing & Ads Lead',
            'Customer Service & Sales Lead',
            'Social Media Editor',
            'Social Media Agent',
        ], array_column($arbabFailVm['cards'], 'label'));

        // Ops Lead Portal (`/my-profile?tab=performance`) matches `/kpis` 1-to-1 and includes deep-links to `/kpis?month=...&owner=...`
        $portalFailResp = $this->actingAs($this->opsLeadUser)
            ->get('/my-profile?tab=performance')
            ->assertOk()
            ->assertSee('Remote Operations Oversight')
            ->assertSee('Action Required')
            ->assertSee('3/4 Remote Teams Passing')
            ->assertSee('1 Open Complaint (1 carried over)')
            ->assertSee('View Scorecard')
            ->assertSee(route('kpi.hub', ['month' => $month, 'owner' => 'laden']));
        $portalFailVm = $portalFailResp->viewData('performanceScorecard');
        $this->assertSame($arbabFailVm['overall_badge'], $portalFailVm['overall_badge']);
        $this->assertCount(4, $portalFailVm['cards']);

        // Home Dashboard card reflects strict pass rule (At Risk, NOT On Target when 3/4 passing)
        $dashFail = $this->actingAs($this->admin)->get(route('dashboard'))->assertOk();
        $dashArbabFail = collect($dashFail->viewData('teamScorecards'))->firstWhere('key', 'arbab');
        $this->assertNotNull($dashArbabFail);
        $this->assertSame('At Risk', $dashArbabFail['status']);
        $this->assertSame('3 / 4 Passing', $dashArbabFail['kpis'][0]['value_label']);

        // =====================================================================
        // STATE 2: Resolve the carried-over complaint within 48h -> ALL 4/4 Remote Teams Pass!
        //          -> Ops Lead flips automatically to 100.0% · Target Met / Passing!
        // =====================================================================
        $carriedComplaint->update([
            'is_staff_mistake' => false,
            'resolved_at' => Carbon::parse('2026-12-01 13:30:00', 'Asia/Qatar'),
        ]);

        $hubPassResp = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $month]))
            ->assertOk()
            ->assertSee('4/4 Remote Teams Passing')
            ->assertSee('Target Met');

        $arbabPass = $hubPassResp->viewData('scorecard')['arbab'];
        $this->assertSame(4, $arbabPass['teams_passing_count']);
        $this->assertSame(4, $arbabPass['total_remote_teams_count']);
        $this->assertSame(0, $arbabPass['teams_needing_attention_count']);
        $this->assertSame(100.0, (float) $arbabPass['overall_score_pct']);
        $this->assertTrue($arbabPass['is_passing_all']);
        $this->assertSame('Target Met', $arbabPass['status_label']);

        // Staff Portal & Home Dashboard both flip cleanly to Target Met / On Target (100%)
        $this->actingAs($this->opsLeadUser)
            ->get('/my-profile?tab=performance')
            ->assertOk()
            ->assertSee('100.0% · Target Met (4/4 Remote Teams Passing)');

        $dashPass = $this->actingAs($this->admin)->get(route('dashboard'))->assertOk();
        $dashArbabPass = collect($dashPass->viewData('teamScorecards'))->firstWhere('key', 'arbab');
        $this->assertSame('On Target', $dashArbabPass['status']);
        $this->assertSame(100, $dashArbabPass['overall_rounded']);
        $this->assertSame('4 / 4 Passing', $dashArbabPass['kpis'][0]['value_label']);
    }
}
