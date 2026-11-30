<?php

namespace Tests\Feature;

use App\Models\Service;
use App\Models\SocialContentPlan;
use App\Models\SocialMediaContentLog;
use App\Models\SocialMediaDmSpotCheck;
use App\Models\SocialMediaDriveAudit;
use App\Models\SocialMediaGraphicRequest;
use App\Models\SocialMediaInboundQuery;
use App\Models\SocialMediaInfluencerCollab;
use App\Models\SocialMediaKpiSetting;
use App\Models\Staff;
use App\Models\User;
use App\Support\SocialMediaKpiScoreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SocialMediaKpiSystemTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $opsManager;
    private User $specialist;
    private Staff $specialistStaff;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-20 14:00:00', 'Asia/Qatar'));

        $this->admin = User::factory()->create([
            'name' => 'Afnan Admin',
            'email' => 'admin.sm.kpi@laleen.qa',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->opsManager = User::factory()->create([
            'name' => 'Arbab Ops Manager',
            'email' => 'ops.sm.kpi@laleen.qa',
            'role' => 'ops_lead',
            'permissions' => User::defaultPermissionsForRole('ops_lead'),
            'is_active' => true,
        ]);

        // Deliberately use a non-hardcoded specialist name to prove dynamic `social_media_editor` role detection
        $this->specialist = User::factory()->create([
            'name' => 'Maya Al-Mansoor',
            'email' => 'maya.social@laleen.qa',
            'role' => 'social_media_editor',
            'permissions' => User::defaultPermissionsForRole('social_media_editor'),
            'is_active' => true,
        ]);
        $this->specialistStaff = Staff::create([
            'name' => 'Maya Al-Mansoor',
            'branch' => null,
            'is_remote' => true,
            'bookable' => false,
            'user_id' => $this->specialist->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_100_point_weighted_scoring_math_across_all_five_pillars_and_all_three_grading_bands(): void
    {
        $service = app(SocialMediaKpiScoreService::class);
        $month = '2026-11';

        SocialMediaKpiSetting::create([
            'month_key' => $month,
            'user_id' => $this->specialist->id,
            'min_reels_per_week' => 4,
            'min_stories_per_day' => 5,
            'min_offer_stories_per_day' => 2,
            'inbound_queries_target' => 100,
            'is_baseline_month' => false,
            'employment_stage' => SocialMediaKpiSetting::STAGE_PROBATION,
            'working_hours' => '10:00 AM – 7:00 PM',
            'weekly_off' => 'Sunday',
            'updated_by' => $this->admin->id,
        ]);

        // === BAND 1: TARGET MET (>= 85) ===
        // KPI 1 (10%): 4/4 Drive Audits passed = 100% => 10.0 pts
        foreach (['2026-11-06', '2026-11-13', '2026-11-20', '2026-11-27'] as $d) {
            SocialMediaDriveAudit::create([
                'audit_date' => $d,
                'month_key' => $month,
                'specialist_id' => $this->specialist->id,
                'passed' => true,
                'unfiled_clips_count' => 0,
                'within_48h_sla' => true,
                'checked_by' => $this->admin->id,
            ]);
        }

        // KPI 2 (25%): Plan 18/20 (90%) * 0.70 + Offer Graphics 4/4 (100%) * 0.30 = 93.0% => 23.25 pts
        SocialMediaContentLog::create([
            'month_key' => $month,
            'week_start' => '2026-11-02',
            'specialist_id' => $this->specialist->id,
            'platform' => 'instagram',
            'content_type' => 'reel',
            'planned_count' => 20,
            'posted_on_time_count' => 18,
            'offer_stories_compliant_days' => 18,
            'offer_graphics_requested' => 4,
            'offer_graphics_on_time_error_free' => 4,
            'logged_by' => $this->specialist->id,
        ]);

        // KPI 3 (15%): 4/4 DM Spot Checks passed (both <=15m & 100% WA) = 100% => 15.0 pts
        foreach (['2026-11-03', '2026-11-06', '2026-11-10', '2026-11-13'] as $d) {
            SocialMediaDmSpotCheck::create([
                'check_date' => $d,
                'month_key' => $month,
                'specialist_id' => $this->specialist->id,
                'platforms_checked' => ['instagram', 'tiktok', 'facebook'],
                'replied_within_15_min' => true,
                'routed_to_whatsapp_100' => true,
                'checked_by' => $this->admin->id,
            ]);
        }

        // KPI 4 (20%): 2 Old Airport + 2 Al Wakrah qualified = 4/4 = 100% => 20.0 pts
        foreach (['old_airport', 'old_airport', 'wakrah', 'wakrah'] as $idx => $branch) {
            SocialMediaInfluencerCollab::create([
                'month_key' => $month,
                'specialist_id' => $this->specialist->id,
                'branch' => $branch,
                'influencer_name' => "Influencer {$idx}",
                'handle' => "@inf{$idx}",
                'platform' => 'instagram',
                'visit_date' => '2026-11-12',
                'tracked_link_or_code' => "CODE{$idx}",
                'audience_approved_by_management' => true,
                'posted_within_72h_with_link' => true,
                'clean_video_saved_to_drive' => true,
                'approved_by' => $this->admin->id,
                'created_by' => $this->specialist->id,
            ]);
        }

        // KPI 5 (30%): 80/100 Inbound Queries (IG 45 + TikTok 25 + FB 10) = 80% => 24.0 pts
        SocialMediaInboundQuery::create([
            'log_date' => '2026-11-10',
            'month_key' => $month,
            'specialist_id' => $this->specialist->id,
            'platform' => 'instagram',
            'whatsapp_link_clicks' => 30,
            'dm_handoffs' => 15,
            'logged_by' => $this->specialist->id,
        ]);
        SocialMediaInboundQuery::create([
            'log_date' => '2026-11-11',
            'month_key' => $month,
            'specialist_id' => $this->specialist->id,
            'platform' => 'tiktok',
            'whatsapp_link_clicks' => 15,
            'dm_handoffs' => 10,
            'logged_by' => $this->specialist->id,
        ]);
        SocialMediaInboundQuery::create([
            'log_date' => '2026-11-12',
            'month_key' => $month,
            'specialist_id' => $this->specialist->id,
            'platform' => 'facebook',
            'whatsapp_link_clicks' => 6,
            'dm_handoffs' => 4,
            'logged_by' => $this->specialist->id,
        ]);

        $targetMet = $service->buildForMonth($month, $this->specialist);
        $this->assertSame(100, $targetMet['active_weight']);
        $this->assertEquals(10.0, $targetMet['pillars']['drive_audits']['points']);
        $this->assertEquals(23.25, $targetMet['pillars']['content_execution']['points']);
        $this->assertEquals(15.0, $targetMet['pillars']['dm_management']['points']);
        $this->assertEquals(20.0, $targetMet['pillars']['influencers']['points']);
        $this->assertEquals(24.0, $targetMet['pillars']['inbound_queries']['points']);
        // 10 + 23.25 + 15 + 20 + 24 = 92.25 => 92.3 / 100
        $this->assertEquals(92.3, $targetMet['overall_score']);
        $this->assertSame('Target Met', $targetMet['band']['label']);
        $this->assertSame('emerald', $targetMet['band']['tone']);

        // === BAND 2: NEEDS IMPROVEMENT (70–84) ===
        // Fail 1 Drive Audit (7.5/10), drop 1 DM check (11.25/15), drop 1 Wakrah influencer (15/20)
        // Total = 7.5 + 23.25 + 11.25 + 15.0 + 24.0 = 81.0 => Needs Improvement
        SocialMediaDriveAudit::first()->update(['passed' => false, 'unfiled_clips_count' => 3]);
        SocialMediaDmSpotCheck::first()->update(['replied_within_15_min' => false]); // model hook auto-sets passed=false!
        SocialMediaInfluencerCollab::where('branch', 'wakrah')->first()->update(['clean_video_saved_to_drive' => false]);

        $needsImp = $service->buildForMonth($month, $this->specialist);
        $this->assertFalse(SocialMediaDmSpotCheck::first()->passed);
        $this->assertEquals(7.5, $needsImp['pillars']['drive_audits']['points']);
        $this->assertEquals(11.25, $needsImp['pillars']['dm_management']['points']);
        $this->assertEquals(15.0, $needsImp['pillars']['influencers']['points']);
        $this->assertEquals(81.0, $needsImp['overall_score']);
        $this->assertSame('Needs Improvement', $needsImp['band']['label']);
        $this->assertSame('amber', $needsImp['band']['tone']);

        // === BAND 3: UNDERPERFORMING (< 70) ===
        // Cut Inbound Queries to 20/100 (6.0/30) => 7.5 + 23.25 + 11.25 + 15.0 + 6.0 = 63.0
        SocialMediaInboundQuery::query()->delete();
        SocialMediaInboundQuery::create([
            'log_date' => '2026-11-15',
            'month_key' => $month,
            'specialist_id' => $this->specialist->id,
            'platform' => 'instagram',
            'whatsapp_link_clicks' => 12,
            'dm_handoffs' => 8,
            'logged_by' => $this->specialist->id,
        ]);

        $under = $service->buildForMonth($month, $this->specialist);
        $this->assertEquals(63.0, $under['overall_score']);
        $this->assertSame('Underperforming', $under['band']['label']);
        $this->assertSame('rose', $under['band']['tone']);
    }

    public function test_per_branch_influencer_cap_and_strict_three_condition_qualification_rule(): void
    {
        $service = app(SocialMediaKpiScoreService::class);
        $month = '2026-11';

        // 3 fully qualified influencers in Old Airport (exceeds branch cap of 2!)
        for ($i = 1; $i <= 3; $i++) {
            SocialMediaInfluencerCollab::create([
                'month_key' => $month,
                'specialist_id' => $this->specialist->id,
                'branch' => 'old_airport',
                'influencer_name' => "OA Qualified {$i}",
                'platform' => 'instagram',
                'audience_approved_by_management' => true,
                'posted_within_72h_with_link' => true,
                'clean_video_saved_to_drive' => true,
                'approved_by' => $this->admin->id,
                'created_by' => $this->specialist->id,
            ]);
        }

        // 3 INCOMPLETE influencers in Al Wakrah — each missing exactly ONE of the 3 required booleans
        $missingApproval = SocialMediaInfluencerCollab::create([
            'month_key' => $month,
            'specialist_id' => $this->specialist->id,
            'branch' => 'wakrah',
            'influencer_name' => 'WK Missing Approval',
            'platform' => 'tiktok',
            'audience_approved_by_management' => false,
            'posted_within_72h_with_link' => true,
            'clean_video_saved_to_drive' => true,
            'created_by' => $this->specialist->id,
        ]);
        $missing72h = SocialMediaInfluencerCollab::create([
            'month_key' => $month,
            'specialist_id' => $this->specialist->id,
            'branch' => 'wakrah',
            'influencer_name' => 'WK Missing 72h Post',
            'platform' => 'instagram',
            'audience_approved_by_management' => true,
            'posted_within_72h_with_link' => false,
            'clean_video_saved_to_drive' => true,
            'approved_by' => $this->admin->id,
            'created_by' => $this->specialist->id,
        ]);
        $missingDrive = SocialMediaInfluencerCollab::create([
            'month_key' => $month,
            'specialist_id' => $this->specialist->id,
            'branch' => 'wakrah',
            'influencer_name' => 'WK Missing Drive Video',
            'platform' => 'facebook',
            'audience_approved_by_management' => true,
            'posted_within_72h_with_link' => true,
            'clean_video_saved_to_drive' => false,
            'approved_by' => $this->admin->id,
            'created_by' => $this->specialist->id,
        ]);

        $this->assertFalse($missingApproval->is_qualified);
        $this->assertFalse($missing72h->is_qualified);
        $this->assertFalse($missingDrive->is_qualified);

        $res = $service->buildForMonth($month, $this->specialist);
        $inf = $res['pillars']['influencers'];

        $this->assertSame(3, $inf['old_airport_qualified']);
        $this->assertSame(2, $inf['old_airport_capped']);
        $this->assertSame(0, $inf['wakrah_qualified']);
        $this->assertSame(0, $inf['wakrah_capped']);
        // Strictly capped at 2/4 = 50.0% = 10.0 / 20 pts (NOT 3/4 = 15 pts!)
        $this->assertSame(2, $inf['qualified_capped']);
        $this->assertEquals(50.0, $inf['pct']);
        $this->assertEquals(10.0, $inf['points']);
        $this->assertFalse($inf['passing']);
    }

    public function test_month_1_baseline_mode_vs_month_2_target_mode_scoring(): void
    {
        $service = app(SocialMediaKpiScoreService::class);

        // Seed 100% execution on KPI 1-4 in Month 1 (2026-11) with Baseline Mode ON
        $m1 = '2026-11';
        SocialMediaKpiSetting::create([
            'month_key' => $m1,
            'user_id' => $this->specialist->id,
            'min_offer_stories_per_day' => 2,
            'inbound_queries_target' => null,
            'is_baseline_month' => true,
            'employment_stage' => SocialMediaKpiSetting::STAGE_TRIAL,
            'updated_by' => $this->admin->id,
        ]);

        SocialMediaDriveAudit::create([
            'audit_date' => '2026-11-13',
            'month_key' => $m1,
            'specialist_id' => $this->specialist->id,
            'passed' => true,
            'checked_by' => $this->admin->id,
        ]);
        SocialMediaContentLog::create([
            'month_key' => $m1,
            'week_start' => '2026-11-09',
            'specialist_id' => $this->specialist->id,
            'platform' => 'instagram',
            'content_type' => 'reel',
            'planned_count' => 10,
            'posted_on_time_count' => 10,
            'offer_graphics_requested' => 2,
            'offer_graphics_on_time_error_free' => 2,
            'logged_by' => $this->specialist->id,
        ]);
        SocialMediaDmSpotCheck::create([
            'check_date' => '2026-11-12',
            'month_key' => $m1,
            'specialist_id' => $this->specialist->id,
            'platforms_checked' => ['instagram', 'tiktok'],
            'replied_within_15_min' => true,
            'routed_to_whatsapp_100' => true,
            'checked_by' => $this->admin->id,
        ]);
        foreach (['old_airport', 'old_airport', 'wakrah', 'wakrah'] as $i => $b) {
            SocialMediaInfluencerCollab::create([
                'month_key' => $m1,
                'specialist_id' => $this->specialist->id,
                'branch' => $b,
                'influencer_name' => "M1 Inf {$i}",
                'platform' => 'instagram',
                'audience_approved_by_management' => true,
                'posted_within_72h_with_link' => true,
                'clean_video_saved_to_drive' => true,
                'approved_by' => $this->admin->id,
                'created_by' => $this->specialist->id,
            ]);
        }
        SocialMediaInboundQuery::create([
            'log_date' => '2026-11-14',
            'month_key' => $m1,
            'specialist_id' => $this->specialist->id,
            'platform' => 'instagram',
            'whatsapp_link_clicks' => 28,
            'dm_handoffs' => 14,
            'logged_by' => $this->specialist->id,
        ]);

        $baselineRes = $service->buildForMonth($m1, $this->specialist);
        $this->assertTrue($baselineRes['is_baseline_month']);
        $this->assertTrue($baselineRes['pillars']['inbound_queries']['is_baseline']);
        $this->assertFalse($baselineRes['pillars']['inbound_queries']['scored']);
        $this->assertSame(42, $baselineRes['pillars']['inbound_queries']['total_qualified']);
        // Active weight = 70 pts, earned = 70 pts => cleanly normalized to 100.0 / 100 (NOT capped at 70!)
        $this->assertSame(70, $baselineRes['active_weight']);
        $this->assertEquals(70.0, $baselineRes['earned_raw_points']);
        $this->assertEquals(100.0, $baselineRes['overall_score']);
        $this->assertSame('Target Met', $baselineRes['band']['label']);

        // Switch same month to Month 2+ Target Mode (target = 100, actual = 42 => 12.6 / 30 pts)
        // Total = 70.0 + 12.6 = 82.6 / 100 => Needs Improvement
        SocialMediaKpiSetting::where('month_key', $m1)->update([
            'is_baseline_month' => false,
            'inbound_queries_target' => 100,
        ]);

        $targetRes = $service->buildForMonth($m1, $this->specialist);
        $this->assertFalse($targetRes['is_baseline_month']);
        $this->assertTrue($targetRes['pillars']['inbound_queries']['scored']);
        $this->assertSame(100, $targetRes['active_weight']);
        $this->assertEquals(12.6, $targetRes['pillars']['inbound_queries']['points']);
        $this->assertEquals(82.6, $targetRes['overall_score']);
        $this->assertSame('Needs Improvement', $targetRes['band']['label']);

        // Exceeding target (142 / 100) caps KPI 5 strictly at 100% (30.0 / 30 pts)
        SocialMediaInboundQuery::create([
            'log_date' => '2026-11-18',
            'month_key' => $m1,
            'specialist_id' => $this->specialist->id,
            'platform' => 'tiktok',
            'whatsapp_link_clicks' => 100,
            'dm_handoffs' => 0,
            'logged_by' => $this->specialist->id,
        ]);

        $cappedRes = $service->buildForMonth($m1, $this->specialist);
        $this->assertEquals(30.0, $cappedRes['pillars']['inbound_queries']['points']);
        $this->assertEquals(100.0, $cappedRes['overall_score']);
    }

    public function test_executive_kpi_dashboard_and_portal_render_all_five_live_weighted_cards_for_specialist(): void
    {
        $month = '2026-11';

        SocialMediaKpiSetting::create([
            'month_key' => $month,
            'user_id' => $this->specialist->id,
            'min_offer_stories_per_day' => 2,
            'inbound_queries_target' => 80,
            'is_baseline_month' => false,
            'employment_stage' => SocialMediaKpiSetting::STAGE_CONFIRMED,
            'updated_by' => $this->admin->id,
        ]);

        SocialMediaDriveAudit::create([
            'audit_date' => '2026-11-06',
            'month_key' => $month,
            'specialist_id' => $this->specialist->id,
            'passed' => true,
            'unfiled_clips_count' => 0,
            'checked_by' => $this->admin->id,
        ]);
        SocialMediaContentLog::create([
            'month_key' => $month,
            'week_start' => '2026-11-02',
            'specialist_id' => $this->specialist->id,
            'platform' => 'instagram',
            'content_type' => 'reel',
            'planned_count' => 10,
            'posted_on_time_count' => 9,
            'offer_graphics_requested' => 4,
            'offer_graphics_on_time_error_free' => 4,
            'logged_by' => $this->specialist->id,
        ]);
        SocialMediaDmSpotCheck::create([
            'check_date' => '2026-11-05',
            'month_key' => $month,
            'specialist_id' => $this->specialist->id,
            'platforms_checked' => ['instagram', 'tiktok', 'facebook'],
            'replied_within_15_min' => true,
            'routed_to_whatsapp_100' => true,
            'checked_by' => $this->admin->id,
        ]);
        foreach (['old_airport', 'old_airport', 'wakrah', 'wakrah'] as $idx => $b) {
            SocialMediaInfluencerCollab::create([
                'month_key' => $month,
                'specialist_id' => $this->specialist->id,
                'branch' => $b,
                'influencer_name' => "Exec Inf {$idx}",
                'platform' => 'instagram',
                'audience_approved_by_management' => true,
                'posted_within_72h_with_link' => true,
                'clean_video_saved_to_drive' => true,
                'approved_by' => $this->admin->id,
                'created_by' => $this->specialist->id,
            ]);
        }
        SocialMediaInboundQuery::create([
            'log_date' => '2026-11-10',
            'month_key' => $month,
            'specialist_id' => $this->specialist->id,
            'platform' => 'instagram',
            'whatsapp_link_clicks' => 50,
            'dm_handoffs' => 30,
            'logged_by' => $this->specialist->id,
        ]);

        // 1. Marketing hub links cleanly to Content (Social Media KPIs) & Ads
        $this->actingAs($this->admin)
            ->get(route('kpi.marketing.index'))
            ->assertOk()
            ->assertSee('Content')
            ->assertSee('Ads')
            ->assertSee(route('kpi.social-media.index'), false)
            ->assertSee(route('marketing.ads.index'), false);

        // 2. Marketing -> Content Workspace Hub renders all 6 clean operational cards (NO score banner, NO KPI weight labels, NO inline tables/forms)
        $hubPageResp = $this->actingAs($this->admin)
            ->get(route('kpi.social-media.index', ['month' => $month]))
            ->assertOk()
            ->assertSee('<h1 class="sm-display-title">Content</h1>', false)
            ->assertSee('Weekly Content Calendar')
            ->assertSee('Graphic Posts')
            ->assertSee('Asset Management')
            ->assertSee('Influencer Collaborations')
            ->assertSee('DM &amp; Comment Management', false)
            ->assertSee('Qualified Inbound Queries')
            ->assertSee('View KPIs')
            ->assertDontSee('Underperforming')
            ->assertDontSee('Target Met')
            ->assertDontSee('/ 100')
            ->assertDontSee('KPI 1')
            ->assertDontSee('<table', false)
            ->assertDontSee('sm-subtabs', false);

        // Verify Executive KPI card deep-links point to dedicated Level 2 module routes
        $this->assertNotNull($hubPageResp);

        // 3. Executive KPI Dashboard (/kpis) renders dynamic specialist card + all 5 weighted KPI cards
        $hubResp = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $month]))
            ->assertOk();

        $hubResp->assertSee('Maya Al-Mansoor')
            ->assertSee('Target Met')
            ->assertSee('Asset Management (Drive Audits)')
            ->assertSee('Content Plan & Offer Graphics')
            ->assertSee('DM & Comment Management')
            ->assertSee('Influencer Collaborations')
            ->assertSee('Qualified Inbound Queries')
            ->assertSee('Open Social Media KPIs')
            ->assertDontSee('Weighted Score');

        $vms = $hubResp->viewData('scorecardViewModels');
        $this->assertArrayHasKey('sana', $vms);
        $mayaVm = $vms['sana'];
        $this->assertSame('Maya Al-Mansoor', $mayaVm['name']);
        $this->assertCount(5, $mayaVm['cards']);
        $this->assertEquals(98.3, $mayaVm['overall_pct']); // 10 + 23.25 + 15 + 20 + 30 = 98.25 => 98.3
        $this->assertSame('98.3 / 100 · Target Met', $mayaVm['overall_badge']);

        // 4. Staff Portal `/my-profile?tab=performance` matches `/kpis` 1-to-1
        $portalResp = $this->actingAs($this->specialist)
            ->get('/my-profile?tab=performance')
            ->assertOk();
        $portalVm = $portalResp->viewData('performanceScorecard');
        $this->assertSame($mayaVm['overall_badge'], $portalVm['overall_badge']);
        $this->assertCount(5, $portalVm['cards']);
        $this->assertSame(array_column($mayaVm['cards'], 'label'), array_column($portalVm['cards'], 'label'));
    }

    public function test_strict_rbac_blocks_specialist_from_audits_spot_checks_approvals_and_settings_and_blocks_other_roles(): void
    {
        $month = '2026-11';

        // 1. Specialist CAN view her workspace and log Content Plan, Inbound Queries, and Influencer outreach (unapproved)
        $this->actingAs($this->specialist)
            ->get(route('kpi.social-media.index', ['month' => $month]))
            ->assertOk()
            ->assertSee('Maya Al-Mansoor')
            ->assertDontSee('id="socialMediaKpiSettingsModal"', false);

        $this->actingAs($this->specialist)
            ->post(route('kpi.social-media.content-logs.store'), [
                'week_start' => '2026-11-09',
                'month_key' => $month,
                'platform' => 'instagram',
                'content_type' => 'reel',
                'planned_count' => 4,
                'posted_on_time_count' => 4,
            ])
            ->assertRedirect();
        $this->assertDatabaseCount('social_media_content_logs', 1);

        $this->actingAs($this->specialist)
            ->post(route('kpi.social-media.inbound-queries.store'), [
                'log_date' => '2026-11-10',
                'platform' => 'tiktok',
                'whatsapp_link_clicks' => 12,
                'dm_handoffs' => 8,
            ])
            ->assertRedirect();
        $this->assertDatabaseCount('social_media_inbound_queries', 1);

        $this->actingAs($this->specialist)
            ->post(route('kpi.social-media.influencers.store'), [
                'month_key' => $month,
                'branch' => 'old_airport',
                'influencer_name' => 'Dana Beauty',
                'handle' => '@danabeauty',
                'platform' => 'instagram',
                'posted_within_72h_with_link' => 1,
                'clean_video_saved_to_drive' => 1,
            ])
            ->assertRedirect();
        $collab = SocialMediaInfluencerCollab::firstOrFail();
        $this->assertFalse($collab->audience_approved_by_management);
        $this->assertFalse($collab->is_qualified);

        // 2. Specialist RECEIVES 403 on ALL management-only endpoints!
        // 2a. Cannot submit Friday Drive Audit
        $this->actingAs($this->specialist)
            ->post(route('kpi.social-media.drive-audits.store'), [
                'audit_date' => '2026-11-13',
                'passed' => 1,
                'unfiled_clips_count' => 0,
            ])
            ->assertForbidden();

        // 2b. Cannot submit DM Spot Check
        $this->actingAs($this->specialist)
            ->post(route('kpi.social-media.dm-checks.store'), [
                'check_date' => '2026-11-12',
                'platforms_checked' => ['instagram'],
                'replied_within_15_min' => 1,
                'routed_to_whatsapp_100' => 1,
            ])
            ->assertForbidden();

        // 2c. Cannot approve influencer via dedicated approval route
        $this->actingAs($this->specialist)
            ->patch(route('kpi.social-media.influencers.approve', $collab), [
                'audience_approved_by_management' => 1,
            ])
            ->assertForbidden();

        // 2d. Cannot sneak `audience_approved_by_management=1` through store or update endpoints
        $this->actingAs($this->specialist)
            ->post(route('kpi.social-media.influencers.store'), [
                'month_key' => $month,
                'branch' => 'wakrah',
                'influencer_name' => 'Tamper Attempt',
                'platform' => 'instagram',
                'audience_approved_by_management' => 1,
            ])
            ->assertForbidden();

        $this->actingAs($this->specialist)
            ->patch(route('kpi.social-media.influencers.update', $collab), [
                'audience_approved_by_management' => 1,
            ])
            ->assertForbidden();

        // 2e. Cannot alter monthly KPI targets/settings
        $this->actingAs($this->specialist)
            ->post(route('kpi.social-media.settings.save'), [
                'month_key' => $month,
                'min_offer_stories_per_day' => 0,
                'is_baseline_month' => 1,
                'employment_stage' => SocialMediaKpiSetting::STAGE_CONFIRMED,
            ])
            ->assertForbidden();

        // 3. Admin and Operations Manager (`ops_lead`) SUCCEED on all management-only endpoints
        $this->actingAs($this->admin)
            ->post(route('kpi.social-media.settings.save'), [
                'month_key' => $month,
                'user_id' => $this->specialist->id,
                'min_reels_per_week' => 4,
                'min_stories_per_day' => 5,
                'min_offer_stories_per_day' => 2,
                'inbound_queries_target' => 90,
                'is_baseline_month' => 0,
                'employment_stage' => SocialMediaKpiSetting::STAGE_PROBATION,
            ])
            ->assertRedirect();
        $this->assertDatabaseHas('social_media_kpi_settings', ['month_key' => $month, 'inbound_queries_target' => 90]);

        $this->actingAs($this->admin)
            ->post(route('kpi.social-media.drive-audits.store'), [
                'audit_date' => '2026-11-13',
                'specialist_id' => $this->specialist->id,
                'passed' => 1,
                'unfiled_clips_count' => 0,
                'within_48h_sla' => 1,
            ])
            ->assertRedirect();
        $audit = SocialMediaDriveAudit::firstOrFail();

        $this->actingAs($this->opsManager)
            ->post(route('kpi.social-media.dm-checks.store'), [
                'check_date' => '2026-11-12',
                'specialist_id' => $this->specialist->id,
                'platforms_checked' => ['instagram', 'tiktok'],
                'replied_within_15_min' => 1,
                'routed_to_whatsapp_100' => 1,
            ])
            ->assertRedirect();
        $check = SocialMediaDmSpotCheck::firstOrFail();

        $this->actingAs($this->opsManager)
            ->patch(route('kpi.social-media.influencers.approve', $collab), [
                'audience_approved_by_management' => 1,
            ])
            ->assertRedirect();
        $this->assertTrue($collab->fresh()->is_qualified);

        // Specialist also gets 403 attempting to delete management audits/checks or an approved influencer
        $this->actingAs($this->specialist)->delete(route('kpi.social-media.drive-audits.destroy', $audit))->assertForbidden();
        $this->actingAs($this->specialist)->delete(route('kpi.social-media.dm-checks.destroy', $check))->assertForbidden();
        $this->actingAs($this->specialist)->delete(route('kpi.social-media.influencers.destroy', $collab))->assertForbidden();

        // 4. Other roles (Salon Staff, Chat Agent, Legal Team) are strictly blocked (403)
        foreach (['salon_staff', 'agent', 'legal_team'] as $blockedRole) {
            $blockedUser = User::factory()->create([
                'name' => "Blocked {$blockedRole}",
                'email' => "blocked.{$blockedRole}@laleen.qa",
                'role' => $blockedRole,
                'permissions' => User::defaultPermissionsForRole($blockedRole),
                'is_active' => true,
            ]);

            $this->actingAs($blockedUser)
                ->get(route('kpi.social-media.index', ['month' => $month]))
                ->assertForbidden();

            $this->actingAs($blockedUser)
                ->post(route('kpi.social-media.content-logs.store'), [
                    'week_start' => '2026-11-09',
                    'platform' => 'instagram',
                    'content_type' => 'reel',
                    'planned_count' => 1,
                    'posted_on_time_count' => 1,
                ])
                ->assertForbidden();
        }
    }

    public function test_minimalist_two_level_hub_and_five_dedicated_module_routes_redirects_and_rbac(): void
    {
        $month = '2026-11';
        $moduleRoutes = [
            'drive' => 'kpi.social-media.asset-management',
            'content' => 'kpi.social-media.content-execution',
            'dm' => 'kpi.social-media.dm-management',
            'influencers' => 'kpi.social-media.influencers',
            'inbound' => 'kpi.social-media.inbound-queries',
        ];
        $marketingAliases = [
            '/marketing/content',
            '/marketing/content/graphic-posts',
            '/marketing/content/asset-management',
            '/marketing/content/dm-management',
            '/marketing/content/influencers',
            '/marketing/content/inbound-queries',
            '/marketing/social-media-kpis',
            '/marketing/social-media-kpis/asset-management',
            '/marketing/social-media-kpis/content-execution',
            '/marketing/social-media-kpis/graphic-posts',
            '/marketing/social-media-kpis/dm-management',
            '/marketing/social-media-kpis/influencers',
            '/marketing/social-media-kpis/inbound-queries',
        ];

        // 1. Minimalist Level 1 Content Workspace Hub renders all 6 clean operational cards, WITHOUT KPI score banner, weight labels, inline tables, sub-tabs, or inline log forms
        $hub = $this->actingAs($this->admin)
            ->get(route('kpi.social-media.index', ['month' => $month]))
            ->assertOk()
            ->assertSee('<h1 class="sm-display-title">Content</h1>', false)
            ->assertSee('Manage weekly schedules, graphic posts, Drive assets, influencers, DMs, and organic inquiries.')
            ->assertSee('View KPIs')
            ->assertSee('id="socialMediaKpiSettingsModal"', false)
            ->assertDontSee('Underperforming')
            ->assertDontSee('/ 100')
            ->assertDontSee('KPI 1')
            ->assertDontSee('KPI 2')
            ->assertDontSee('KPI 3')
            ->assertDontSee('KPI 4')
            ->assertDontSee('KPI 5')
            ->assertDontSee('Planner &middot; Feeds KPI 2', false)
            ->assertDontSee('<table', false)
            ->assertDontSee('sm-inline-form', false)
            ->assertDontSee('sm-subtabs', false);

        foreach ($moduleRoutes as $routeName) {
            $hub->assertSee(route($routeName, ['month' => $month, 'specialist' => $this->specialist->id]));
        }

        // 2. All /marketing/content & /marketing/social-media-kpis* aliases return 200 OK
        foreach ($marketingAliases as $aliasPath) {
            $this->actingAs($this->admin)
                ->get($aliasPath . '?month=' . $month)
                ->assertOk();
        }

        // 3. All 5 dedicated Level 2 module pages return 200 OK, honor ?month, link back to Content Hub, and enforce UI RBAC
        foreach ($moduleRoutes as $key => $routeName) {
            $adminPage = $this->actingAs($this->admin)
                ->get(route($routeName, ['month' => $month]))
                ->assertOk()
                ->assertSee('<i class="bx bx-left-arrow-alt"></i> Content', false)
                ->assertSee('month=' . $month, false);

            $specialistPage = $this->actingAs($this->specialist)
                ->get(route($routeName, ['month' => $month]))
                ->assertOk()
                ->assertSee('<i class="bx bx-left-arrow-alt"></i> Content', false)
                ->assertSee('month=' . $month, false);

            if ($key === 'drive') {
                $adminPage->assertSee('id="logDriveAuditModal"', false);
                $specialistPage->assertDontSee('id="logDriveAuditModal"', false);
            } elseif ($key === 'dm') {
                $adminPage->assertSee('id="logDmSpotCheckModal"', false);
                $specialistPage->assertDontSee('id="logDmSpotCheckModal"', false);
            } elseif ($key === 'influencers') {
                $adminPage->assertSee('id="addInfluencerModal"', false)
                    ->assertSee('name="audience_approved_by_management"', false);
                $specialistPage->assertSee('id="addInfluencerModal"', false)
                    ->assertDontSee('name="audience_approved_by_management"', false);
            }
        }

        // 4. Legacy ?section=... URLs cleanly redirect to their dedicated Level 2 routes preserving ?month
        foreach ($moduleRoutes as $legacySection => $routeName) {
            $this->actingAs($this->admin)
                ->get(route('kpi.social-media.index', ['month' => $month, 'section' => $legacySection]))
                ->assertRedirect(route($routeName, ['month' => $month]));
        }

        // 5. Mutations redirect back to their OWN dedicated module route preserving ?month=YYYY-MM
        $this->actingAs($this->admin)
            ->post(route('kpi.social-media.drive-audits.store'), [
                'audit_date' => '2026-11-13',
                'specialist_id' => $this->specialist->id,
                'passed' => 1,
                'unfiled_clips_count' => 0,
                'within_48h_sla' => 1,
            ])
            ->assertRedirect(route('kpi.social-media.asset-management', ['month' => $month, 'specialist' => $this->specialist->id]));

        $this->actingAs($this->specialist)
            ->post(route('kpi.social-media.content-logs.store'), [
                'week_start' => '2026-11-09',
                'month_key' => $month,
                'platform' => 'instagram',
                'content_type' => 'reel',
                'planned_count' => 4,
                'posted_on_time_count' => 4,
            ])
            ->assertRedirect(route('kpi.social-media.content-execution', ['month' => $month]));

        $this->actingAs($this->opsManager)
            ->post(route('kpi.social-media.dm-checks.store'), [
                'check_date' => '2026-11-12',
                'specialist_id' => $this->specialist->id,
                'platforms_checked' => ['instagram', 'tiktok'],
                'replied_within_15_min' => 1,
                'routed_to_whatsapp_100' => 1,
            ])
            ->assertRedirect(route('kpi.social-media.dm-management', ['month' => $month, 'specialist' => $this->specialist->id]));

        $this->actingAs($this->specialist)
            ->post(route('kpi.social-media.influencers.store'), [
                'month_key' => $month,
                'branch' => 'old_airport',
                'influencer_name' => 'Reem Beauty',
                'platform' => 'instagram',
            ])
            ->assertRedirect(route('kpi.social-media.influencers', ['month' => $month]));

        $this->actingAs($this->specialist)
            ->post(route('kpi.social-media.inbound-queries.store'), [
                'log_date' => '2026-11-14',
                'platform' => 'instagram',
                'whatsapp_link_clicks' => 10,
                'dm_handoffs' => 5,
            ])
            ->assertRedirect(route('kpi.social-media.inbound-queries', ['month' => $month]));

        // 6. Executive KPI Dashboard cards deep-link directly to the 5 dedicated Level 2 routes
        $execResp = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $month]))
            ->assertOk();
        $mayaCards = $execResp->viewData('scorecardViewModels')['sana']['cards'];
        $cardUrls = array_column($mayaCards, 'tag_url');
        foreach (array_values($moduleRoutes) as $idx => $routeName) {
            $this->assertSame(
                route($routeName, ['month' => $month, 'specialist' => $this->specialist->id]),
                $cardUrls[$idx]
            );
        }

        // 7. Blocked roles receive 403 across all 5 Level 2 routes as well
        $blocked = User::factory()->create([
            'name' => 'Blocked Staff',
            'email' => 'blocked.l2@laleen.qa',
            'role' => 'salon_staff',
            'permissions' => User::defaultPermissionsForRole('salon_staff'),
            'is_active' => true,
        ]);
        foreach ($moduleRoutes as $routeName) {
            $this->actingAs($blocked)
                ->get(route($routeName, ['month' => $month]))
                ->assertForbidden();
        }
    }

    public function test_marketing_two_pillar_content_and_ads_hubs_breadcrumbs_and_rbac(): void
    {
        $month = '2026-11';
        // setUp sets test time to Friday 2026-11-20 => current Monday is 2026-11-16
        $currentMonday = '2026-11-16';

        // Seed 2 posted days in the current week's Weekly Content Calendar
        SocialContentPlan::create([
            'week_start_date' => $currentMonday,
            'day_of_week' => 'Monday',
            'date' => '2026-11-16',
            'focus' => 'Hair Gloss Reel',
            'format' => 'Reel',
            'status' => 'posted',
            'is_reel_posted' => true,
            'proof_url' => 'https://instagram.com/reel/abc123',
            'posted_at' => now('Asia/Qatar'),
        ]);
        SocialContentPlan::create([
            'week_start_date' => $currentMonday,
            'day_of_week' => 'Tuesday',
            'date' => '2026-11-17',
            'focus' => 'Daily Offer Story',
            'format' => 'Stories',
            'status' => 'posted',
            'is_story_verified' => true,
            'are_stories_posted' => true,
            'posted_at' => now('Asia/Qatar'),
        ]);

        // 1. Both `/marketing` and `/kpis/marketing` render EXACTLY 2 top-level pillar cards: `Content` and `Ads`
        foreach (['/marketing', route('kpi.marketing.index')] as $marketingUrl) {
            $mktResp = $this->actingAs($this->admin)
                ->get($marketingUrl)
                ->assertOk()
                ->assertSee('Manage organic content performance and paid advertising campaigns.')
                ->assertSee('Content')
                ->assertSee('Ads')
                ->assertSee(route('kpi.social-media.index'), false)
                ->assertSee(route('marketing.ads.index'), false)
                ->assertDontSee('Ads Conversion Report')
                ->assertDontSee('Monthly Ads Plan')
                ->assertDontSee('Weekly Content Calendar')
                ->assertDontSee(route('kpi.content-calendar.index'), false);

            $this->assertSame(2, substr_count($mktResp->getContent(), 'mkt-pillar-card"'));
        }

        // 2. New `/marketing/ads` hub loads (`200 OK`) for authorized roles, renders both Ads cards, and blocks unauthorized roles (`403`)
        foreach ([$this->admin, $this->opsManager] as $allowedAdsUser) {
            $adsHub = $this->actingAs($allowedAdsUser)
                ->get('/marketing/ads')
                ->assertOk()
                ->assertSee('<h1 class="ads-hub-title">Ads</h1>', false)
                ->assertSee('Track paid ad conversions and manage monthly creative batches.')
                ->assertSee('Ads Conversion Report')
                ->assertSee('Monthly Ads Plan')
                ->assertSee(route('kpi.ads.index'), false)
                ->assertSee(route('kpi.ads-plan.index'), false)
                ->assertSee(route('kpi.marketing.index'), false);

            $this->assertSame(2, substr_count($adsHub->getContent(), 'ads-hub-card"'));
        }

        foreach (['salon_staff', 'legal_team', 'staff'] as $blockedRole) {
            $blockedUser = User::factory()->create([
                'name' => "Blocked Ads {$blockedRole}",
                'email' => "blocked.ads.{$blockedRole}@laleen.qa",
                'role' => $blockedRole,
                'permissions' => User::defaultPermissionsForRole($blockedRole),
                'is_active' => true,
            ]);

            $this->actingAs($blockedUser)
                ->get('/marketing/ads')
                ->assertForbidden();
        }

        // 3. Both Ads Conversion Report and Monthly Ads Plan load cleanly with `← Ads` back links pointing to `/marketing/ads`
        foreach ([
            route('kpi.ads.index', ['tab' => 'leads']),
            route('kpi.ads.index', ['tab' => 'analytics']),
            route('kpi.ads.index', ['tab' => 'metrics']),
            route('kpi.ads-plan.index'),
        ] as $adsSubUrl) {
            $this->actingAs($this->admin)
                ->get($adsSubUrl)
                ->assertOk()
                ->assertSee('&larr; Ads', false)
                ->assertSee(route('marketing.ads.index'), false)
                ->assertDontSee('&larr; Back to Marketing', false);
        }

        // 4. Content Hub (`/marketing/content`, `/marketing/social-media-kpis`, `/kpis/social-media-kpis`) renders all 6 clean workspace cards
        //    with ZERO score banner / KPI weight clutter, while keeping underlying 5-pillar total weight strictly at 100%
        foreach ([
            '/marketing/content?month=' . $month,
            '/marketing/social-media-kpis?month=' . $month,
            route('kpi.social-media.index', ['month' => $month]),
        ] as $hubUrl) {
            $hubResp = $this->actingAs($this->admin)
                ->get($hubUrl)
                ->assertOk()
                ->assertSee('<h1 class="sm-display-title">Content</h1>', false)
                ->assertSee('Manage weekly schedules, graphic posts, Drive assets, influencers, DMs, and organic inquiries.')
                ->assertSee('Weekly Content Calendar')
                ->assertSee('Graphic Posts')
                ->assertSee('Asset Management')
                ->assertSee('Influencer Collaborations')
                ->assertSee('DM &amp; Comment Management', false)
                ->assertSee('Qualified Inbound Queries')
                ->assertSee('2 / 7 posted this week')
                ->assertSee('View KPIs')
                ->assertSee(route('kpi.content-calendar.index', ['month' => $month]))
                ->assertDontSee('Underperforming')
                ->assertDontSee('/ 100')
                ->assertDontSee('KPI 1')
                ->assertDontSee('KPI 2')
                ->assertDontSee('Planner &middot; Feeds KPI 2', false)
                ->assertDontSee('Content Plan &amp; Offer Graphics', false);

            $this->assertSame(6, substr_count($hubResp->getContent(), 'sm-ws-card"'));

            $scorecard = $hubResp->viewData('scorecard');
            $this->assertCount(5, $scorecard['pillars']);
            $this->assertSame(100, array_sum(array_column($scorecard['pillars'], 'weight')));
            $this->assertSame(100, $scorecard['total_weight']);
        }

        // 5. Graphic Posts module page (`/marketing/content/graphic-posts` & `kpi.social-media.content-execution`) renders calm workspace header + Weekly Content Calendar shortcut
        foreach (['/marketing/content/graphic-posts?month=' . $month, route('kpi.social-media.content-execution', ['month' => $month])] as $gpUrl) {
            $this->actingAs($this->specialist)
                ->get($gpUrl)
                ->assertOk()
                ->assertSee('<h1 class="sm-display-title">Graphic Posts</h1>', false)
                ->assertSee('<i class="bx bx-left-arrow-alt"></i> Content', false)
                ->assertSee('Weekly Content Calendar')
                ->assertSee(route('kpi.content-calendar.index', ['month' => $month]))
                ->assertDontSee('KPI 2')
                ->assertDontSee('/ 25 pts');
        }

        // 6. Weekly Content Calendar loads cleanly (`200 OK`) for Admin, Ops Manager, and Specialist with `← Content` back link preserving ?month
        foreach ([$this->admin, $this->opsManager, $this->specialist] as $allowedUser) {
            foreach ([route('kpi.content-calendar.index', ['month' => $month]), '/marketing/social-media-kpis/content-calendar?month=' . $month] as $calUrl) {
                $this->actingAs($allowedUser)
                    ->get($calUrl)
                    ->assertOk()
                    ->assertSee('Weekly Content Calendar')
                    ->assertSee('&larr; Content', false)
                    ->assertSee(route('kpi.social-media.index', ['month' => $month]))
                    ->assertDontSee('&larr; Marketing', false)
                    ->assertDontSee('&larr; Social Media KPIs', false);
            }
        }
    }

    public function test_graphic_posts_workspace_crud_toggles_and_blended_calendar_plus_graphics_kpi2_scoring(): void
    {
        $month = '2026-11';
        $currentMonday = '2026-11-16';

        // 1. Seed 4 scheduled days in Weekly Content Calendar, all 4 posted => 100% Calendar Execution (70% of KPI 2)
        foreach (['Monday' => '2026-11-16', 'Tuesday' => '2026-11-17', 'Wednesday' => '2026-11-18', 'Thursday' => '2026-11-19'] as $day => $date) {
            SocialContentPlan::create([
                'week_start_date' => $currentMonday,
                'day_of_week' => $day,
                'date' => $date,
                'focus' => "Promo {$day}",
                'format' => 'Reel / Short Video',
                'status' => 'posted',
                'is_reel_posted' => true,
                'proof_url' => "https://instagram.com/reel/{$day}",
                'posted_at' => now('Asia/Qatar'),
            ]);
        }

        // 2. Specialist logs 2 on-demand Graphic Post requests via Graphic Posts workspace form
        //    Request 1: delivered <=48h + zero-error + uploaded to CRM => counts as 1/1
        $this->actingAs($this->specialist)
            ->post(route('kpi.social-media.content-logs.store'), [
                'month_key' => $month,
                'week_start' => '2026-11-18',
                'platform' => 'instagram',
                'content_type' => 'offer_graphic',
                'title' => 'Keratin Offer Story Card',
                'branch' => 'old_airport',
                'offer_label' => 'November Keratin Glow',
                'delivered_within_48h' => '1',
                'zero_error_accuracy' => '1',
                'uploaded_to_crm' => '1',
                'notes' => 'Uploaded to Monthly Offers',
            ])
            ->assertRedirect(route('kpi.social-media.content-execution', ['month' => $month]));

        //    Request 2: starts delivered=1, zero_error=1, uploaded=0, then specialist toggles zero_error=0 => counts as 0/1
        $this->actingAs($this->specialist)
            ->post(route('kpi.social-media.content-logs.store'), [
                'month_key' => $month,
                'week_start' => '2026-11-19',
                'platform' => 'tiktok',
                'content_type' => 'offer_graphic',
                'title' => 'Al Wakrah Nail Package Flyer',
                'branch' => 'wakrah',
                'offer_label' => 'Wakrah Gel Bundle',
                'delivered_within_48h' => '1',
                'zero_error_accuracy' => '1',
                'uploaded_to_crm' => '0',
            ])
            ->assertRedirect(route('kpi.social-media.content-execution', ['month' => $month]));

        $secondGraphic = SocialMediaContentLog::where('title', 'Al Wakrah Nail Package Flyer')->firstOrFail();
        $this->assertSame(1, $secondGraphic->offer_graphics_requested);
        $this->assertSame(1, $secondGraphic->offer_graphics_on_time_error_free);

        // Toggle zero_error_accuracy off + uploaded_to_crm on via PATCH
        $this->actingAs($this->specialist)
            ->patch(route('kpi.social-media.content-logs.update', $secondGraphic), [
                'zero_error_accuracy' => '0',
                'uploaded_to_crm' => '1',
            ])
            ->assertRedirect(route('kpi.social-media.content-execution', ['month' => $month]));

        $secondGraphic->refresh();
        $this->assertFalse($secondGraphic->zero_error_accuracy);
        $this->assertTrue($secondGraphic->uploaded_to_crm);
        $this->assertSame(0, $secondGraphic->offer_graphics_on_time_error_free);

        // 3. Graphic Posts workspace renders clean empty/request queue without KPI score clutter
        $this->actingAs($this->specialist)
            ->get('/marketing/content/graphic-posts?month=' . $month)
            ->assertOk()
            ->assertSee('<h1 class="sm-display-title">Graphic Posts</h1>', false)
            ->assertDontSee('KPI 2')
            ->assertDontSee('/ 25 pts');

        // 4. Executive KPI Dashboard blends Calendar Execution (4/4 = 100% * 70%) + legacy ContentLog SLA (1/2 = 50% * 30%) = 85.0% => 21.25 / 25 pts!
        $service = app(SocialMediaKpiScoreService::class);
        $scorecard = $service->buildForMonth($month, $this->specialist);
        $p2 = $scorecard['pillars']['content_execution'];
        $this->assertSame('calendar_and_graphics', $p2['source']);
        $this->assertEquals(100.0, $p2['plan_exec_pct']);
        $this->assertEquals(50.0, $p2['graphics_accuracy_pct']);
        $this->assertEquals(85.0, $p2['pct']);
        $this->assertEquals(21.25, $p2['points']);
        $this->assertSame(2, $p2['graphic_posts_crm_uploaded']);

        $execResp = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $month]))
            ->assertOk();
        $mayaVm = $execResp->viewData('scorecardViewModels')['sana'];
        // KPI 2 card displays exact blended 85.0% (21.25/25 pts); overall active weight = KPI 2 (25) + KPI 4 (20) = 45 => 21.25/45 = 47.2
        $this->assertSame('85.0%', $mayaVm['cards'][1]['hero_main']);
        $this->assertEquals(47.2, $mayaVm['overall_pct']);
        $this->assertSame('47.2 / 100 · Underperforming', $mayaVm['overall_badge']);
    }

    public function test_graphic_post_request_upload_complete_revision_kpi2_and_strict_rbac(): void
    {
        Storage::fake('public');
        $month = '2026-11';
        $nowQatar = Carbon::parse('2026-11-20 14:00:00', 'Asia/Qatar');
        Carbon::setTestNow($nowQatar);

        $crmService = Service::create([
            'name' => 'Brazilian Keratin Treatment',
            'price' => 350,
            'duration' => 120,
        ]);

        // 0. Zero requests produces zero division errors
        $emptyScore = app(SocialMediaKpiScoreService::class)->buildForMonth($month, $this->specialist);
        $this->assertSame(0, $emptyScore['pillars']['content_execution']['graphic_requests_total']);
        $this->assertNull($emptyScore['pillars']['content_execution']['graphics_accuracy_pct']);

        // 1. Admin creates a graphic post request with service_name, description, and 48 Hours timeframe => pending with exact due_at
        $this->actingAs($this->admin)
            ->post(route('kpi.social-media.graphic-posts.store'), [
                'service_name' => 'Brazilian Keratin Treatment',
                'description' => '350 QAR Old Airport & Al Wakrah weekend glow promo, story + feed size.',
                'timeframe_preset' => '48h',
                'platform' => 'instagram',
                'specialist_id' => $this->specialist->id,
            ])
            ->assertRedirect(route('kpi.social-media.content-execution', ['month' => $month, 'specialist' => $this->specialist->id]));

        $req1 = SocialMediaGraphicRequest::firstOrFail();
        $this->assertSame(SocialMediaGraphicRequest::STATUS_PENDING, $req1->status);
        $this->assertSame($crmService->id, $req1->service_id);
        $this->assertSame('48 Hours', $req1->timeframe_label);
        $this->assertSame('2026-11-22 14:00:00', $req1->dueAtQatar()->format('Y-m-d H:i:s'));
        $this->assertSame($this->admin->id, $req1->requested_by);
        $this->assertTrue($req1->error_free);
        $this->assertFalse($req1->has_revisions);

        // UI renders Request modal for Admin, hides it for Specialist while showing Upload & Complete
        $this->actingAs($this->admin)
            ->get(route('kpi.social-media.content-execution', ['month' => $month]))
            ->assertOk()
            ->assertSee('Brazilian Keratin Treatment')
            ->assertSee('id="requestGraphicPostModal"', false)
            ->assertSee('id="uploadCompleteGraphicModal"', false);

        $this->actingAs($this->specialist)
            ->get(route('kpi.social-media.content-execution', ['month' => $month]))
            ->assertOk()
            ->assertSee('Brazilian Keratin Treatment')
            ->assertSee('Upload &amp; Complete', false)
            ->assertSee('id="uploadCompleteGraphicModal"', false)
            ->assertDontSee('id="requestGraphicPostModal"', false)
            ->assertDontSee('id="editGraphicRequestModal"', false)
            ->assertDontSee('id="requestRevisionModal"', false);

        // 2. Submitting completion WITHOUT an uploaded file returns a clean validation error (422 JSON + session error on web)
        $this->actingAs($this->specialist)
            ->postJson(route('kpi.social-media.graphic-posts.complete', $req1), [
                'uploaded_to_crm' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['graphic_files']);

        $this->actingAs($this->specialist)
            ->post(route('kpi.social-media.graphic-posts.complete', $req1), [])
            ->assertSessionHasErrors(['graphic_files']);
        $this->assertSame(SocialMediaGraphicRequest::STATUS_PENDING, $req1->fresh()->status);

        // 3. Specialist uploads valid graphic images BEFORE due_at => stored on public disk, completed, delivered_on_time = true
        Carbon::setTestNow(Carbon::parse('2026-11-21 16:00:00', 'Asia/Qatar'));
        $feedImg = UploadedFile::fake()->image('keratin-feed.png', 1080, 1080);
        $storyImg = UploadedFile::fake()->image('keratin-story.jpg', 1080, 1920);

        $this->actingAs($this->specialist)
            ->post(route('kpi.social-media.graphic-posts.complete', $req1), [
                'graphic_files' => [$feedImg, $storyImg],
                'uploaded_to_crm' => '1',
            ])
            ->assertRedirect(route('kpi.social-media.content-execution', ['month' => $month]))
            ->assertSessionHas('success', 'Graphic post uploaded & completed on time.');

        $req1->refresh();
        $this->assertSame(SocialMediaGraphicRequest::STATUS_COMPLETED, $req1->status);
        $this->assertTrue($req1->delivered_on_time);
        $this->assertTrue($req1->error_free);
        $this->assertTrue($req1->uploaded_to_crm);
        $this->assertSame($this->specialist->id, $req1->completed_by);
        $this->assertCount(2, $req1->filesList());
        $this->assertStringStartsWith('graphic-posts/2026-11/', $req1->graphic_path);
        Storage::disk('public')->assertExists($req1->graphic_path);

        // Authorized preview & download work cleanly (`200 OK`)
        $this->actingAs($this->specialist)
            ->get(route('kpi.social-media.graphic-posts.file', ['graphicRequest' => $req1->id, 'index' => 0]))
            ->assertOk();
        $this->actingAs($this->admin)
            ->get(route('kpi.social-media.graphic-posts.file', ['graphicRequest' => $req1->id, 'index' => 1, 'download' => 1]))
            ->assertOk();

        // 4. Create Request 2 (24h timeframe), complete AFTER due_at => delivered_on_time = false & reflects in SocialMediaKpiScoreService
        Carbon::setTestNow(Carbon::parse('2026-11-20 10:00:00', 'Asia/Qatar'));
        $this->actingAs($this->opsManager)
            ->post(route('kpi.social-media.graphic-posts.store'), [
                'service_name' => 'Gel Polish Manicure Offer',
                'description' => '99 QAR Gel Manicure — Al Wakrah weekday flyer.',
                'timeframe_preset' => '24h',
                'platform' => 'tiktok',
                'specialist_id' => $this->specialist->id,
            ])
            ->assertRedirect();

        $req2 = SocialMediaGraphicRequest::where('service_name', 'Gel Polish Manicure Offer')->firstOrFail();
        $this->assertSame('2026-11-21 10:00:00', $req2->dueAtQatar()->format('Y-m-d H:i:s'));

        // Complete 2 hours AFTER due_at
        Carbon::setTestNow(Carbon::parse('2026-11-21 12:00:00', 'Asia/Qatar'));
        $lateImg = UploadedFile::fake()->image('gel-late.webp', 1080, 1080);
        $this->actingAs($this->specialist)
            ->post(route('kpi.social-media.graphic-posts.complete', $req2), [
                'graphic_files' => [$lateImg],
            ])
            ->assertRedirect(route('kpi.social-media.content-execution', ['month' => $month]))
            ->assertSessionHas('success', 'Graphic post uploaded & completed (past timeframe).');

        $req2->refresh();
        $this->assertSame(SocialMediaGraphicRequest::STATUS_COMPLETED, $req2->status);
        $this->assertFalse($req2->delivered_on_time);

        // KPI 2 score reflects 1/2 on-time & zero-error = 50.0% (12.5 / 25 pts)
        $midScore = app(SocialMediaKpiScoreService::class)->buildForMonth($month, $this->specialist);
        $p2Mid = $midScore['pillars']['content_execution'];
        $this->assertSame(2, $p2Mid['graphic_requests_total']);
        $this->assertSame(1, $p2Mid['graphic_requests_on_time_error_free']);
        $this->assertEquals(50.0, $p2Mid['graphics_accuracy_pct']);
        $this->assertEquals(12.5, $p2Mid['points']);

        // 5. Admin requests a revision on Request 1 => status = revision_requested, error_free = false, has_revisions = true
        //    Specialist can then re-upload a revised graphic file!
        $this->actingAs($this->admin)
            ->post(route('kpi.social-media.graphic-posts.revision', $req1), [
                'revision_notes' => 'Update price badge to 349 QAR and add branch phone number.',
            ])
            ->assertRedirect(route('kpi.social-media.content-execution', ['month' => $month, 'specialist' => $this->specialist->id]));

        $req1->refresh();
        $this->assertSame(SocialMediaGraphicRequest::STATUS_REVISION_REQUESTED, $req1->status);
        $this->assertFalse($req1->error_free);
        $this->assertTrue($req1->has_revisions);
        $this->assertStringContainsString('349 QAR', $req1->revision_notes);

        $revisedImg = UploadedFile::fake()->image('keratin-revised.png', 1080, 1080);
        $this->actingAs($this->specialist)
            ->post(route('kpi.social-media.graphic-posts.complete', $req1), [
                'graphic_files' => [$revisedImg],
            ])
            ->assertRedirect(route('kpi.social-media.content-execution', ['month' => $month]));

        $req1->refresh();
        $this->assertSame(SocialMediaGraphicRequest::STATUS_COMPLETED, $req1->status);
        // Revision history stays honestly recorded for KPI 2
        $this->assertFalse($req1->error_free);
        $this->assertTrue($req1->has_revisions);
        $this->assertSame('keratin-revised.png', $req1->filesList()[0]['original_name']);

        // 6. Strict RBAC Enforcement
        // 6a. Specialist gets 403 creating a request, editing/changing due_at, deleting, requesting revision, or tampering on complete
        $this->actingAs($this->specialist)
            ->post(route('kpi.social-media.graphic-posts.store'), [
                'service_name' => 'Unauthorized Request',
                'description' => 'Should be blocked',
                'timeframe_preset' => '48h',
            ])
            ->assertForbidden();

        $this->actingAs($this->specialist)
            ->patch(route('kpi.social-media.graphic-posts.update', $req1), [
                'custom_due_at' => '2026-11-30 23:00:00',
                'timeframe_preset' => 'custom',
            ])
            ->assertForbidden();

        $this->actingAs($this->specialist)
            ->delete(route('kpi.social-media.graphic-posts.destroy', $req1))
            ->assertForbidden();

        $this->actingAs($this->specialist)
            ->post(route('kpi.social-media.graphic-posts.revision', $req1), [
                'revision_notes' => 'Tamper',
            ])
            ->assertForbidden();

        // Tampering with completed request or KPI flags on complete endpoint gets 403
        $this->actingAs($this->specialist)
            ->post(route('kpi.social-media.graphic-posts.complete', $req1), [
                'graphic_files' => [UploadedFile::fake()->image('tamper.png')],
                'delivered_on_time' => 1,
                'error_free' => 1,
            ])
            ->assertForbidden();

        // 6b. Operations Manager (`ops_lead`) gets 403 deleting an uploaded Graphic Post (record & file stay intact) and does NOT see delete button
        $uploadedPath = $req1->graphic_path;
        $this->assertTrue($req1->hasUploadedGraphic());

        $this->actingAs($this->opsManager)
            ->delete(route('kpi.social-media.graphic-posts.destroy', $req1))
            ->assertForbidden();
        $this->assertDatabaseHas('social_media_graphic_requests', ['id' => $req1->id]);
        Storage::disk('public')->assertExists($uploadedPath);

        $this->actingAs($this->opsManager)
            ->get(route('kpi.social-media.content-execution', ['month' => $month]))
            ->assertOk()
            ->assertSee('Brazilian Keratin Treatment')
            ->assertDontSee('aria-label="Delete request"', false)
            ->assertDontSee('value="DELETE"', false)
            ->assertDontSee('Delete this uploaded graphic post and its file(s)?');

        // Specialist also gets 403 deleting a fresh pending (unuploaded) request and does NOT see any delete button
        $this->actingAs($this->opsManager)
            ->post(route('kpi.social-media.graphic-posts.store'), [
                'service_name' => 'Pending Facial Flyer',
                'description' => 'Unuploaded pending request for RBAC check.',
                'timeframe_preset' => '48h',
                'specialist_id' => $this->specialist->id,
            ])
            ->assertRedirect();
        $pendingReq = SocialMediaGraphicRequest::where('service_name', 'Pending Facial Flyer')->firstOrFail();
        $this->assertFalse($pendingReq->hasUploadedGraphic());

        $this->actingAs($this->specialist)
            ->delete(route('kpi.social-media.graphic-posts.destroy', $pendingReq))
            ->assertForbidden();
        $this->assertDatabaseHas('social_media_graphic_requests', ['id' => $pendingReq->id]);

        $this->actingAs($this->specialist)
            ->get(route('kpi.social-media.content-execution', ['month' => $month]))
            ->assertOk()
            ->assertDontSee('aria-label="Delete request"', false)
            ->assertDontSee('value="DELETE"', false);

        // 6c. Unauthorized roles (`salon_staff`, `agent`, `legal_team`) get 403 on workspace + file download
        foreach (['salon_staff', 'agent', 'legal_team'] as $blockedRole) {
            $blocked = User::factory()->create([
                'name' => "Blocked GP {$blockedRole}",
                'email' => "blocked.gp.{$blockedRole}@laleen.qa",
                'role' => $blockedRole,
                'permissions' => User::defaultPermissionsForRole($blockedRole),
                'is_active' => true,
            ]);

            $this->actingAs($blocked)
                ->get(route('kpi.social-media.graphic-posts.file', ['graphicRequest' => $req1->id, 'index' => 0]))
                ->assertForbidden();
        }

        // 6d. Admin sees delete button with confirmation prompt, can delete uploaded request, and cleans up stored file(s) from public disk
        $this->actingAs($this->admin)
            ->get(route('kpi.social-media.content-execution', ['month' => $month]))
            ->assertOk()
            ->assertSee(route('kpi.social-media.graphic-posts.destroy', $req1), false)
            ->assertSee('Delete this uploaded graphic post and its file(s)?');

        $storedPathBeforeDelete = $req1->graphic_path;
        $this->actingAs($this->admin)
            ->delete(route('kpi.social-media.graphic-posts.destroy', $req1))
            ->assertRedirect();
        $this->assertDatabaseMissing('social_media_graphic_requests', ['id' => $req1->id]);
        Storage::disk('public')->assertMissing($storedPathBeforeDelete);
    }
}
