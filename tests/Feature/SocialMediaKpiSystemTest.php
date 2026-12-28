<?php

namespace Tests\Feature;

use App\Models\AdLeadEntry;
use App\Models\KpiAdsConversionReport;
use App\Models\Lead;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\SocialContentPlan;
use App\Models\SocialDailyStoryLog;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SocialMediaKpiSystemTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $opsManager;
    private User $specialist;
    private Staff $specialistStaff;
    private User $socialAgent;
    private Staff $socialAgentStaff;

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

        // Deliberately use non-hardcoded names to prove dynamic `social_media_editor` and `social_media_agent` role detection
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

        $this->socialAgent = User::factory()->create([
            'name' => 'Laila Al-Kuwari',
            'email' => 'laila.agent@laleen.qa',
            'role' => 'social_media_agent',
            'permissions' => User::defaultPermissionsForRole('social_media_agent'),
            'is_active' => true,
        ]);
        $this->socialAgentStaff = Staff::create([
            'name' => 'Laila Al-Kuwari',
            'branch' => null,
            'is_remote' => true,
            'bookable' => false,
            'user_id' => $this->socialAgent->id,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_100_point_weighted_scoring_math_across_split_editor_and_agent_scorecards_and_all_three_grading_bands(): void
    {
        $service = app(SocialMediaKpiScoreService::class);
        $month = '2026-11';

        SocialMediaKpiSetting::create([
            'month_key' => $month,
            'user_id' => null,
            'min_reels_per_week' => 4,
            'min_stories_per_day' => 5,
            'min_offer_stories_per_day' => 2,
            'inbound_queries_target' => 100,
            'influencers_per_branch_target' => 2,
            'is_baseline_month' => false,
            'employment_stage' => SocialMediaKpiSetting::STAGE_PROBATION,
            'working_hours' => '10:00 AM – 7:00 PM',
            'weekly_off' => 'Sunday',
            'updated_by' => $this->admin->id,
        ]);

        // =====================================================================
        // PART A: SOCIAL MEDIA EDITOR — Dual-Brand Content Execution (50% Salon + 50% Rituals = 100%)
        //   Obsolete Graphic Posts (35%) and Asset Management / Drive Audits (20%) are completely removed.
        // =====================================================================
        $salonDay = \App\Models\MonthlyStoryDay::create([
            'brand' => \App\Support\ContentCalendarBrand::SALON,
            'day_number' => 1,
            'scheduled_date' => '2026-11-10',
            'theme' => 'Salon Glow Day',
        ]);
        for ($s = 1; $s <= 5; $s++) {
            \App\Models\MonthlyStorySlot::create([
                'monthly_story_day_id' => $salonDay->id,
                'brand' => \App\Support\ContentCalendarBrand::SALON,
                'scheduled_date' => '2026-11-10',
                'slot_number' => $s,
                'status' => \App\Models\MonthlyStorySlot::STATUS_PUBLISHED,
                'published_at' => Carbon::create(2026, 11, 10, 14, 0, 0, 'Asia/Qatar'),
            ]);
        }
        for ($r = 1; $r <= 5; $r++) {
            \App\Models\MonthlyReelItem::create([
                'brand' => \App\Support\ContentCalendarBrand::SALON,
                'day_number' => $r,
                'scheduled_date' => '2026-11-' . str_pad((string) ($r + 5), 2, '0', STR_PAD_LEFT),
                'service_or_topic' => "Salon Reel {$r}",
                'status' => \App\Models\MonthlyReelItem::STATUS_PUBLISHED,
                'published_at' => Carbon::create(2026, 11, $r + 5, 16, 0, 0, 'Asia/Qatar'),
            ]);
        }

        $ritualsDay = \App\Models\MonthlyStoryDay::create([
            'brand' => \App\Support\ContentCalendarBrand::RITUALS,
            'day_number' => 1,
            'scheduled_date' => '2026-11-10',
            'theme' => 'Rituals Hair Detox',
        ]);
        for ($s = 1; $s <= 5; $s++) {
            \App\Models\MonthlyStorySlot::create([
                'monthly_story_day_id' => $ritualsDay->id,
                'brand' => \App\Support\ContentCalendarBrand::RITUALS,
                'scheduled_date' => '2026-11-10',
                'slot_number' => $s,
                'status' => \App\Models\MonthlyStorySlot::STATUS_PUBLISHED,
                'published_at' => Carbon::create(2026, 11, 10, 16, 0, 0, 'Asia/Karachi'),
            ]);
        }
        for ($r = 1; $r <= 5; $r++) {
            \App\Models\MonthlyReelItem::create([
                'brand' => \App\Support\ContentCalendarBrand::RITUALS,
                'day_number' => $r,
                'scheduled_date' => '2026-11-' . str_pad((string) ($r + 5), 2, '0', STR_PAD_LEFT),
                'service_or_topic' => "Rituals Reel {$r}",
                'status' => $r <= 4 ? \App\Models\MonthlyReelItem::STATUS_PUBLISHED : \App\Models\MonthlyReelItem::STATUS_PENDING,
                'published_at' => $r <= 4 ? Carbon::create(2026, 11, $r + 5, 18, 0, 0, 'Asia/Karachi') : null,
            ]);
        }

        // Band 1 — Target Met (>= 85): Salon 10/10 (100% => 50.0 pts) + Rituals 9/10 (90% => 45.0 pts) = 95.0 / 100
        $editorTargetMet = $service->buildEditorScorecard($month, $this->specialist);
        $this->assertSame(100, $editorTargetMet['active_weight']);
        $this->assertSame(['laleen_beauty_salon', 'laleen_rituals'], array_keys($editorTargetMet['pillars']));
        $this->assertArrayNotHasKey('graphic_posts', $editorTargetMet['pillars']);
        $this->assertArrayNotHasKey('drive_audits', $editorTargetMet['pillars']);
        $this->assertEquals(50.0, $editorTargetMet['pillars']['laleen_beauty_salon']['points']);
        $this->assertEquals(45.0, $editorTargetMet['pillars']['laleen_rituals']['points']);
        $this->assertEquals(95.0, $editorTargetMet['overall_score']);
        $this->assertSame('Target Met', $editorTargetMet['band']['label']);
        $this->assertSame('emerald', $editorTargetMet['band']['tone']);

        // Band 2 — Needs Improvement (70–84): mark 3 Rituals stories pending (Rituals 6/10 = 60% => 30.0 pts)
        // Total = 50.0 + 30.0 = 80.0 / 100
        \App\Models\MonthlyStorySlot::where('brand', \App\Support\ContentCalendarBrand::RITUALS)
            ->where('slot_number', '>=', 3)
            ->update(['status' => \App\Models\MonthlyStorySlot::STATUS_PENDING, 'published_at' => null]);

        $editorNeedsImp = $service->buildEditorScorecard($month, $this->specialist);
        $this->assertEquals(50.0, $editorNeedsImp['pillars']['laleen_beauty_salon']['points']);
        $this->assertEquals(30.0, $editorNeedsImp['pillars']['laleen_rituals']['points']);
        $this->assertEquals(80.0, $editorNeedsImp['overall_score']);
        $this->assertSame('Needs Improvement', $editorNeedsImp['band']['label']);
        $this->assertSame('amber', $editorNeedsImp['band']['tone']);

        // Band 3 — Underperforming (< 70): mark all 5 Salon reels pending (Salon 5/10 = 50% => 25.0 pts)
        // Total = 25.0 + 30.0 = 55.0 / 100
        \App\Models\MonthlyReelItem::where('brand', \App\Support\ContentCalendarBrand::SALON)
            ->update(['status' => \App\Models\MonthlyReelItem::STATUS_PENDING, 'published_at' => null]);
        $editorUnder = $service->buildEditorScorecard($month, $this->specialist);
        $this->assertEquals(25.0, $editorUnder['pillars']['laleen_beauty_salon']['points']);
        $this->assertEquals(55.0, $editorUnder['overall_score']);
        $this->assertSame('Underperforming', $editorUnder['band']['label']);
        $this->assertSame('rose', $editorUnder['band']['tone']);

        // =====================================================================
        // PART B: SOCIAL MEDIA AGENT (Queries 45% + Influencers 30% + DM SLA 25% = 100%)
        // =====================================================================
        // DM SLA (25%): 4/4 spot checks passed = 100% => 25.0 pts
        foreach (['2026-11-03', '2026-11-06', '2026-11-10', '2026-11-13'] as $d) {
            SocialMediaDmSpotCheck::create([
                'check_date' => $d,
                'month_key' => $month,
                'specialist_id' => $this->socialAgent->id,
                'platforms_checked' => ['instagram', 'tiktok', 'facebook'],
                'replied_within_15_min' => true,
                'routed_to_whatsapp_100' => true,
                'checked_by' => $this->admin->id,
            ]);
        }

        // Influencers (30%): 2 Old Airport + 2 Al Wakrah qualified = 4/4 = 100% => 30.0 pts
        foreach (['old_airport', 'old_airport', 'wakrah', 'wakrah'] as $idx => $branch) {
            SocialMediaInfluencerCollab::create([
                'month_key' => $month,
                'specialist_id' => $this->socialAgent->id,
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
                'created_by' => $this->socialAgent->id,
            ]);
        }

        // Inbound Queries (45%): 80/100 Qualified Organic CRM Leads (IG 45 + TikTok 25 + FB 10) = 80% => 36.0 pts
        $this->seedQualifiedOrganicLeads($month, 45, 25, 10, 50000001);

        // Band 1 — Target Met (>= 85): 36.0 + 30.0 + 25.0 = 91.0 / 100
        $agentTargetMet = $service->buildAgentScorecard($month, $this->socialAgent);
        $this->assertSame(100, $agentTargetMet['active_weight']);
        $this->assertEquals(36.0, $agentTargetMet['pillars']['inbound_queries']['points']);
        $this->assertEquals(30.0, $agentTargetMet['pillars']['influencers']['points']);
        $this->assertEquals(25.0, $agentTargetMet['pillars']['dm_management']['points']);
        $this->assertEquals(91.0, $agentTargetMet['overall_score']);
        $this->assertSame('Target Met', $agentTargetMet['band']['label']);
        $this->assertSame('emerald', $agentTargetMet['band']['tone']);

        // Band 2 — Needs Improvement (70–84): fail 1 DM check (18.75/25) + drop 1 Wakrah influencer (22.5/30)
        // Total = 36.0 + 22.5 + 18.75 = 77.25 => 77.3 / 100
        SocialMediaDmSpotCheck::first()->update(['replied_within_15_min' => false]); // model hook auto-sets passed=false
        SocialMediaInfluencerCollab::where('branch', 'wakrah')->first()->update(['clean_video_saved_to_drive' => false]);

        $agentNeedsImp = $service->buildAgentScorecard($month, $this->socialAgent);
        $this->assertFalse(SocialMediaDmSpotCheck::first()->passed);
        $this->assertEquals(18.75, $agentNeedsImp['pillars']['dm_management']['points']);
        $this->assertEquals(22.5, $agentNeedsImp['pillars']['influencers']['points']);
        $this->assertEquals(77.3, $agentNeedsImp['overall_score']);
        $this->assertSame('Needs Improvement', $agentNeedsImp['band']['label']);
        $this->assertSame('amber', $agentNeedsImp['band']['tone']);

        // Band 3 — Underperforming (< 70): cut Qualified Organic Leads to 20/100 (9.0/45) => 9.0 + 22.5 + 18.75 = 50.25 => 50.3 / 100
        Lead::query()->organicSocial()->delete();
        $this->seedQualifiedOrganicLeads($month, 20, 0, 0, 50100001);

        $agentUnder = $service->buildAgentScorecard($month, $this->socialAgent);
        $this->assertEquals(50.3, $agentUnder['overall_score']);
        $this->assertSame('Underperforming', $agentUnder['band']['label']);
        $this->assertSame('rose', $agentUnder['band']['tone']);
    }

    public function test_per_branch_influencer_cap_and_strict_three_condition_qualification_rule(): void
    {
        $service = app(SocialMediaKpiScoreService::class);
        $month = '2026-11';

        // 3 fully qualified influencers in Old Airport (exceeds default branch cap of 2!)
        for ($i = 1; $i <= 3; $i++) {
            SocialMediaInfluencerCollab::create([
                'month_key' => $month,
                'specialist_id' => $this->socialAgent->id,
                'branch' => 'old_airport',
                'influencer_name' => "OA Qualified {$i}",
                'platform' => 'instagram',
                'audience_approved_by_management' => true,
                'posted_within_72h_with_link' => true,
                'clean_video_saved_to_drive' => true,
                'approved_by' => $this->admin->id,
                'created_by' => $this->socialAgent->id,
            ]);
        }

        // 3 INCOMPLETE influencers in Al Wakrah — each missing exactly ONE of the 3 required booleans
        $missingApproval = SocialMediaInfluencerCollab::create([
            'month_key' => $month,
            'specialist_id' => $this->socialAgent->id,
            'branch' => 'wakrah',
            'influencer_name' => 'WK Missing Approval',
            'platform' => 'tiktok',
            'audience_approved_by_management' => false,
            'posted_within_72h_with_link' => true,
            'clean_video_saved_to_drive' => true,
            'created_by' => $this->socialAgent->id,
        ]);
        $missing72h = SocialMediaInfluencerCollab::create([
            'month_key' => $month,
            'specialist_id' => $this->socialAgent->id,
            'branch' => 'wakrah',
            'influencer_name' => 'WK Missing 72h Post',
            'platform' => 'instagram',
            'audience_approved_by_management' => true,
            'posted_within_72h_with_link' => false,
            'clean_video_saved_to_drive' => true,
            'approved_by' => $this->admin->id,
            'created_by' => $this->socialAgent->id,
        ]);
        $missingDrive = SocialMediaInfluencerCollab::create([
            'month_key' => $month,
            'specialist_id' => $this->socialAgent->id,
            'branch' => 'wakrah',
            'influencer_name' => 'WK Missing Drive Video',
            'platform' => 'facebook',
            'audience_approved_by_management' => true,
            'posted_within_72h_with_link' => true,
            'clean_video_saved_to_drive' => false,
            'approved_by' => $this->admin->id,
            'created_by' => $this->socialAgent->id,
        ]);

        $this->assertFalse($missingApproval->is_qualified);
        $this->assertFalse($missing72h->is_qualified);
        $this->assertFalse($missingDrive->is_qualified);

        $res = $service->buildAgentScorecard($month, $this->socialAgent);
        $inf = $res['pillars']['influencers'];

        $this->assertSame(3, $inf['old_airport_qualified']);
        $this->assertSame(2, $inf['old_airport_capped']);
        $this->assertSame(0, $inf['wakrah_qualified']);
        $this->assertSame(0, $inf['wakrah_capped']);
        // Strictly capped at 2/4 = 50.0% = 15.0 / 30 pts (NOT 3/4 = 22.5 pts!)
        $this->assertSame(2, $inf['qualified_capped']);
        $this->assertEquals(50.0, $inf['pct']);
        $this->assertEquals(15.0, $inf['points']);
        $this->assertFalse($inf['passing']);

        // Configurable influencers_per_branch_target = 3 (total target 6): OA 3/3 + WK 0/3 = 3/6 = 50% = 15.0 / 30 pts
        SocialMediaKpiSetting::create([
            'month_key' => $month,
            'user_id' => null,
            'min_offer_stories_per_day' => 2,
            'influencers_per_branch_target' => 3,
            'employment_stage' => SocialMediaKpiSetting::STAGE_CONFIRMED,
            'updated_by' => $this->admin->id,
        ]);
        $customRes = $service->buildAgentScorecard($month, $this->socialAgent)['pillars']['influencers'];
        $this->assertSame(3, $customRes['old_airport_target']);
        $this->assertSame(6, $customRes['total_target']);
        $this->assertSame(3, $customRes['old_airport_capped']);
        $this->assertEquals(15.0, $customRes['points']);
    }

    public function test_month_1_baseline_mode_vs_month_2_target_mode_scoring(): void
    {
        $service = app(SocialMediaKpiScoreService::class);

        // Seed 100% execution on Agent's Influencers (30%) & DM SLA (25%) in Month 1 (2026-11) with Baseline Mode ON
        $m1 = '2026-11';
        SocialMediaKpiSetting::create([
            'month_key' => $m1,
            'user_id' => null,
            'min_offer_stories_per_day' => 2,
            'inbound_queries_target' => null,
            'influencers_per_branch_target' => 2,
            'is_baseline_month' => true,
            'employment_stage' => SocialMediaKpiSetting::STAGE_TRIAL,
            'updated_by' => $this->admin->id,
        ]);

        SocialMediaDmSpotCheck::create([
            'check_date' => '2026-11-12',
            'month_key' => $m1,
            'specialist_id' => $this->socialAgent->id,
            'platforms_checked' => ['instagram', 'tiktok'],
            'replied_within_15_min' => true,
            'routed_to_whatsapp_100' => true,
            'checked_by' => $this->admin->id,
        ]);
        foreach (['old_airport', 'old_airport', 'wakrah', 'wakrah'] as $i => $b) {
            SocialMediaInfluencerCollab::create([
                'month_key' => $m1,
                'specialist_id' => $this->socialAgent->id,
                'branch' => $b,
                'influencer_name' => "M1 Inf {$i}",
                'platform' => 'instagram',
                'audience_approved_by_management' => true,
                'posted_within_72h_with_link' => true,
                'clean_video_saved_to_drive' => true,
                'approved_by' => $this->admin->id,
                'created_by' => $this->socialAgent->id,
            ]);
        }
        $this->seedQualifiedOrganicLeads($m1, 42, 0, 0, 50200001);

        $baselineRes = $service->buildAgentScorecard($m1, $this->socialAgent);
        $this->assertTrue($baselineRes['is_baseline_month']);
        $this->assertTrue($baselineRes['pillars']['inbound_queries']['is_baseline']);
        $this->assertFalse($baselineRes['pillars']['inbound_queries']['scored']);
        $this->assertSame(42, $baselineRes['pillars']['inbound_queries']['total_qualified']);
        // Active weight = 55 pts (30 Influencers + 25 DM SLA), earned = 55 pts => cleanly normalized to 100.0 / 100!
        $this->assertSame(55, $baselineRes['active_weight']);
        $this->assertEquals(55.0, $baselineRes['earned_raw_points']);
        $this->assertEquals(100.0, $baselineRes['overall_score']);
        $this->assertSame('Target Met', $baselineRes['band']['label']);

        // Switch same month to Month 2+ Target Mode (target = 100, actual = 42 => 18.9 / 45 pts)
        // Total = 55.0 + 18.9 = 73.9 / 100 => Needs Improvement
        SocialMediaKpiSetting::where('month_key', $m1)->update([
            'is_baseline_month' => false,
            'inbound_queries_target' => 100,
        ]);

        $targetRes = $service->buildAgentScorecard($m1, $this->socialAgent);
        $this->assertFalse($targetRes['is_baseline_month']);
        $this->assertTrue($targetRes['pillars']['inbound_queries']['scored']);
        $this->assertSame(100, $targetRes['active_weight']);
        $this->assertEquals(18.9, $targetRes['pillars']['inbound_queries']['points']);
        $this->assertEquals(73.9, $targetRes['overall_score']);
        $this->assertSame('Needs Improvement', $targetRes['band']['label']);

        // Exceeding target (142 / 100) caps Inbound Queries strictly at 100% (45.0 / 45 pts)
        $this->seedQualifiedOrganicLeads($m1, 0, 100, 0, 50300001);

        $cappedRes = $service->buildAgentScorecard($m1, $this->socialAgent);
        $this->assertEquals(45.0, $cappedRes['pillars']['inbound_queries']['points']);
        $this->assertEquals(100.0, $cappedRes['overall_score']);
    }

    public function test_executive_kpi_dashboard_and_portal_render_split_editor_and_agent_100_point_scorecards(): void
    {
        $month = '2026-11';

        SocialMediaKpiSetting::create([
            'month_key' => $month,
            'user_id' => null,
            'min_offer_stories_per_day' => 2,
            'inbound_queries_target' => 80,
            'influencers_per_branch_target' => 2,
            'is_baseline_month' => false,
            'employment_stage' => SocialMediaKpiSetting::STAGE_CONFIRMED,
            'updated_by' => $this->admin->id,
        ]);

        // Editor data: Laleen Beauty Salon 100% (50/50) + Laleen Rituals 100% (50/50) => 100.0 / 100
        foreach ([\App\Support\ContentCalendarBrand::SALON, \App\Support\ContentCalendarBrand::RITUALS] as $brandKey) {
            $storyDay = \App\Models\MonthlyStoryDay::create([
                'brand' => $brandKey,
                'day_number' => 1,
                'scheduled_date' => '2026-11-10',
                'theme' => "Exec {$brandKey} Day",
            ]);
            for ($s = 1; $s <= 4; $s++) {
                \App\Models\MonthlyStorySlot::create([
                    'monthly_story_day_id' => $storyDay->id,
                    'brand' => $brandKey,
                    'scheduled_date' => '2026-11-10',
                    'slot_number' => $s,
                    'status' => \App\Models\MonthlyStorySlot::STATUS_PUBLISHED,
                    'published_at' => Carbon::create(2026, 11, 10, 12, 0, 0, \App\Support\ContentCalendarBrand::timezone($brandKey)),
                ]);
            }
            \App\Models\MonthlyReelItem::create([
                'brand' => $brandKey,
                'day_number' => 1,
                'scheduled_date' => '2026-11-12',
                'service_or_topic' => "Exec {$brandKey} Reel",
                'status' => \App\Models\MonthlyReelItem::STATUS_PUBLISHED,
                'published_at' => Carbon::create(2026, 11, 12, 15, 0, 0, \App\Support\ContentCalendarBrand::timezone($brandKey)),
            ]);
        }

        // Agent data: Queries 80/80 = 100% (45/45), Influencers 4/4 = 100% (30/30), DM SLA 1/1 = 100% (25/25) => 100.0 / 100
        SocialMediaDmSpotCheck::create([
            'check_date' => '2026-11-05',
            'month_key' => $month,
            'specialist_id' => $this->socialAgent->id,
            'platforms_checked' => ['instagram', 'tiktok', 'facebook'],
            'replied_within_15_min' => true,
            'routed_to_whatsapp_100' => true,
            'checked_by' => $this->admin->id,
        ]);
        foreach (['old_airport', 'old_airport', 'wakrah', 'wakrah'] as $idx => $b) {
            SocialMediaInfluencerCollab::create([
                'month_key' => $month,
                'specialist_id' => $this->socialAgent->id,
                'branch' => $b,
                'influencer_name' => "Exec Inf {$idx}",
                'platform' => 'instagram',
                'audience_approved_by_management' => true,
                'posted_within_72h_with_link' => true,
                'clean_video_saved_to_drive' => true,
                'approved_by' => $this->admin->id,
                'created_by' => $this->socialAgent->id,
            ]);
        }
        $this->seedQualifiedOrganicLeads($month, 80, 0, 0, 50400001);

        // 1. Marketing hub links cleanly to Content, Social Media Management & Ads for Admin
        $this->actingAs($this->admin)
            ->get(route('kpi.marketing.index'))
            ->assertOk()
            ->assertSee('Content')
            ->assertSee('Social Media Management')
            ->assertSee('Ads')
            ->assertSee(route('kpi.social-media.index'), false)
            ->assertSee(route('marketing.social-media-management.index'), false)
            ->assertSee(route('marketing.ads.index'), false);

        // 2. Marketing -> Content Hub renders Monthly Content Calendar card (both brands); Social Media Management Hub renders 3 SMM cards
        foreach ([$this->admin, $this->specialist, $this->socialAgent] as $viewer) {
            $hubPageResp = $this->actingAs($viewer)
                ->get(route('kpi.social-media.index', ['month' => $month]))
                ->assertOk()
                ->assertSee('<h1 class="sm-display-title">Content</h1>', false)
                ->assertSee('Monthly Content Calendar')
                ->assertSee('Laleen Beauty Salon')
                ->assertSee('Laleen Rituals')
                ->assertDontSee('Graphic Posts')
                ->assertDontSee('Asset Management')
                ->assertDontSee('Influencer Collaborations')
                ->assertDontSee('DM &amp; Comment Management', false)
                ->assertDontSee('Qualified Inbound Queries')
                ->assertSee('View KPIs')
                ->assertDontSee('Underperforming')
                ->assertDontSee('Target Met')
                ->assertDontSee('/ 100')
                ->assertDontSee('KPI 1')
                ->assertDontSee('<table', false)
                ->assertDontSee('sm-subtabs', false);

            $this->assertSame(1, substr_count($hubPageResp->getContent(), 'class="sm-ws-card sm-ws-featured"'));

            $smmHubResp = $this->actingAs($viewer)
                ->get(route('marketing.social-media-management.index', ['month' => $month]))
                ->assertOk()
                ->assertSee('<h1 class="sm-display-title">Social Media Management</h1>', false)
                ->assertSee('Influencer Collaborations')
                ->assertSee('DM &amp; Comment Management', false)
                ->assertSee('Qualified Inbound Queries')
                ->assertDontSee('Weekly Content Calendar')
                ->assertDontSee('Graphic Posts')
                ->assertDontSee('Asset Management')
                ->assertSee('View KPIs');

            $this->assertSame(3, substr_count($smmHubResp->getContent(), 'sm-ws-card"'));
        }

        // 3. Executive KPI Dashboard (/kpis) renders BOTH distinct 100-point role scorecards: Social Media Editor + Social Media Agent
        $hubResp = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $month]))
            ->assertOk();

        $hubResp->assertSee('Maya Al-Mansoor')
            ->assertSee('Social Media Editor')
            ->assertSee('Dual-Brand Content Execution')
            ->assertSee('Laila Al-Kuwari')
            ->assertSee('Social Media Agent')
            ->assertSee('Target Met')
            ->assertSee('Laleen Beauty Salon Content Plan')
            ->assertSee('Laleen Rituals Content Plan')
            ->assertDontSee('Graphic Posts On-Time & Zero-Error')
            ->assertDontSee('Asset Management (Drive Audits)')
            ->assertDontSee('2-Week Free Trial — 3-Pillar')
            ->assertSee('Qualified Inbound Queries')
            ->assertSee('Influencer Collaborations')
            ->assertSee('DM & Comment Management SLA')
            ->assertSee('Open Content Workspace')
            ->assertDontSee('Weighted Score');

        $vms = $hubResp->viewData('scorecardViewModels');
        $editorKey = 'sm_editor_' . $this->specialist->id;
        $agentKey = 'sm_agent_' . $this->socialAgent->id;
        $this->assertArrayHasKey($editorKey, $vms);
        $this->assertArrayHasKey($agentKey, $vms);

        $editorVm = $vms[$editorKey];
        $this->assertSame('Maya Al-Mansoor', $editorVm['name']);
        $this->assertSame('Social Media Editor', $editorVm['role_label']);
        $this->assertSame('Social Media Editor · Dual-Brand Content Execution — 100-Point Scorecard', $editorVm['role_subtitle']);
        $this->assertCount(2, $editorVm['cards']);
        $this->assertSame(['Laleen Beauty Salon Content Plan', 'Laleen Rituals Content Plan'], array_column($editorVm['cards'], 'label'));
        $this->assertEquals(100.0, $editorVm['overall_pct']);
        $this->assertSame('100.0 / 100 · Target Met', $editorVm['overall_badge']);

        $agentVm = $vms[$agentKey];
        $this->assertSame('Laila Al-Kuwari', $agentVm['name']);
        $this->assertSame('Social Media Agent', $agentVm['role_label']);
        $this->assertCount(3, $agentVm['cards']);
        $this->assertEquals(100.0, $agentVm['overall_pct']);
        $this->assertSame('100.0 / 100 · Target Met', $agentVm['overall_badge']);

        // 4. Staff Portal `/my-profile?tab=performance` matches `/kpis` 1-to-1 for BOTH Editor and Agent
        $editorPortalResp = $this->actingAs($this->specialist)
            ->get('/my-profile?tab=performance')
            ->assertOk();
        $editorPortalVm = $editorPortalResp->viewData('performanceScorecard');
        $this->assertSame($editorVm['overall_badge'], $editorPortalVm['overall_badge']);
        $this->assertCount(2, $editorPortalVm['cards']);
        $this->assertSame(array_column($editorVm['cards'], 'label'), array_column($editorPortalVm['cards'], 'label'));

        $agentPortalResp = $this->actingAs($this->socialAgent)
            ->get('/my-profile?tab=performance')
            ->assertOk();
        $agentPortalVm = $agentPortalResp->viewData('performanceScorecard');
        $this->assertSame($agentVm['overall_badge'], $agentPortalVm['overall_badge']);
        $this->assertCount(3, $agentPortalVm['cards']);
        $this->assertSame(array_column($agentVm['cards'], 'label'), array_column($agentPortalVm['cards'], 'label'));
    }

    public function test_strict_rbac_enforces_split_editor_and_agent_guardrails_management_locks_and_blocks_other_roles(): void
    {
        $month = '2026-11';
        $weekStart = '2026-11-16';

        // 1. Both Editor and Agent CAN view /marketing/content (all 6 cards, NO Settings modal)
        foreach ([$this->specialist, $this->socialAgent] as $teamMember) {
            $this->actingAs($teamMember)
                ->get(route('kpi.social-media.index', ['month' => $month]))
                ->assertOk()
                ->assertDontSee('id="socialMediaKpiSettingsModal"', false);
        }

        // 2. Editor CAN execute Content Calendar updates & Graphic Posts logs, CANNOT delete Calendar plan or mutate Influencers / Leads / Paid Ads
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
            ->delete(route('kpi.content-calendar.destroy-week'), ['week_start_date' => $weekStart])
            ->assertForbidden();
        $this->actingAs($this->opsManager)
            ->delete(route('kpi.content-calendar.destroy-week'), ['week_start_date' => $weekStart])
            ->assertForbidden();

        // Editor is strictly read-only on Influencers (403 on create/store) and blocked on Leads & Paid Ads
        $this->actingAs($this->specialist)->get(route('kpi.social-media.influencers.create'))->assertForbidden();
        $this->actingAs($this->specialist)->post(route('kpi.social-media.influencers.store'), [
            'month_key' => $month,
            'branch' => 'old_airport',
            'influencer_name' => 'Blocked Editor Collab',
            'platform' => 'instagram',
        ])->assertForbidden();
        $this->actingAs($this->specialist)->get(route('leads.index'))->assertForbidden();
        $this->actingAs($this->specialist)->post(route('leads.social.store'), [
            'customer_name' => 'Blocked Editor Lead',
            'country_code' => '974',
            'phone_number' => '55500099',
            'source' => 'organic_instagram',
        ])->assertForbidden();

        // 3. Agent CAN submit Influencer briefs (always unapproved), CANNOT mutate Weekly Content Calendar, Graphic Posts, or Paid Ads
        $this->actingAs($this->socialAgent)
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
        $this->assertSame($this->socialAgent->id, $collab->specialist_id);
        $this->assertFalse($collab->audience_approved_by_management);
        $this->assertFalse($collab->is_qualified);

        // Agent gets 403 on Calendar mutations & Graphic Posts mutations
        $this->actingAs($this->socialAgent)->post(route('kpi.content-calendar.update'), [
            'week_start_date' => $weekStart,
            'days' => [],
        ])->assertForbidden();
        $this->actingAs($this->socialAgent)->delete(route('kpi.content-calendar.destroy-week'), [
            'week_start_date' => $weekStart,
        ])->assertForbidden();
        $this->actingAs($this->socialAgent)->post(route('kpi.social-media.content-logs.store'), [
            'week_start' => '2026-11-09',
            'month_key' => $month,
            'platform' => 'instagram',
            'content_type' => 'reel',
            'planned_count' => 4,
            'posted_on_time_count' => 4,
        ])->assertForbidden();

        // 4. BOTH Editor and Agent RECEIVE 403 on ALL management-only & Paid Ads endpoints!
        foreach ([$this->specialist, $this->socialAgent] as $teamMember) {
            $this->actingAs($teamMember)->post(route('kpi.social-media.drive-audits.store'), [
                'audit_date' => '2026-11-13',
                'passed' => 1,
                'unfiled_clips_count' => 0,
            ])->assertForbidden();

            $this->actingAs($teamMember)->post(route('kpi.social-media.dm-checks.store'), [
                'check_date' => '2026-11-12',
                'platforms_checked' => ['instagram'],
                'replied_within_15_min' => 1,
                'routed_to_whatsapp_100' => 1,
            ])->assertForbidden();

            $this->actingAs($teamMember)->patch(route('kpi.social-media.influencers.approve', $collab), [
                'audience_approved_by_management' => 1,
            ])->assertForbidden();

            $this->actingAs($teamMember)->post(route('kpi.social-media.influencers.store'), [
                'month_key' => $month,
                'branch' => 'wakrah',
                'influencer_name' => 'Tamper Attempt',
                'platform' => 'instagram',
                'audience_approved_by_management' => 1,
            ])->assertForbidden();

            $this->actingAs($teamMember)->patch(route('kpi.social-media.influencers.update', $collab), [
                'audience_approved_by_management' => 1,
            ])->assertForbidden();

            $this->actingAs($teamMember)->post(route('kpi.social-media.settings.save'), [
                'month_key' => $month,
                'min_offer_stories_per_day' => 0,
                'is_baseline_month' => 1,
                'employment_stage' => SocialMediaKpiSetting::STAGE_CONFIRMED,
            ])->assertForbidden();

            $this->actingAs($teamMember)->post(route('kpi.social-media.inbound-queries.store'), [
                'log_date' => '2026-11-10',
                'platform' => 'tiktok',
                'whatsapp_link_clicks' => 12,
                'dm_handoffs' => 8,
            ])->assertForbidden();

            // Paid Ads strictly forbidden (`403`) for both Social Media roles
            $this->actingAs($teamMember)->get(route('marketing.ads.index'))->assertForbidden();
            $this->actingAs($teamMember)->get(route('kpi.ads.index'))->assertForbidden();
            $this->actingAs($teamMember)->get(route('kpi.ads-plan.index'))->assertForbidden();
        }

        // 5. Admin and Operations Manager (`ops_lead`) SUCCEED on management endpoints; Influencer approval is strictly Admin-only
        $this->actingAs($this->admin)
            ->post(route('kpi.social-media.settings.save'), [
                'month_key' => $month,
                'min_reels_per_week' => 4,
                'min_stories_per_day' => 5,
                'min_offer_stories_per_day' => 2,
                'inbound_queries_target' => 90,
                'influencers_per_branch_target' => 3,
                'is_baseline_month' => 0,
                'employment_stage' => SocialMediaKpiSetting::STAGE_PROBATION,
            ])
            ->assertRedirect();
        $this->assertDatabaseHas('social_media_kpi_settings', [
            'month_key' => $month,
            'inbound_queries_target' => 90,
            'influencers_per_branch_target' => 3,
        ]);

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
                'specialist_id' => $this->socialAgent->id,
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
            ->assertForbidden();
        $this->assertFalse($collab->fresh()->is_qualified);

        $this->actingAs($this->admin)
            ->patch(route('kpi.social-media.influencers.approve', $collab), [
                'audience_approved_by_management' => 1,
            ])
            ->assertRedirect();
        $this->assertTrue($collab->fresh()->is_qualified);

        // Neither Editor nor Agent can delete audits, checks, or influencers
        foreach ([$this->specialist, $this->socialAgent] as $teamMember) {
            $this->actingAs($teamMember)->delete(route('kpi.social-media.drive-audits.destroy', $audit))->assertForbidden();
            $this->actingAs($teamMember)->delete(route('kpi.social-media.dm-checks.destroy', $check))->assertForbidden();
            $this->actingAs($teamMember)->delete(route('kpi.social-media.influencers.destroy', $collab))->assertForbidden();
        }

        // 6. Other authenticated roles (Salon Staff, Chat Agent, Legal Team) CAN view Marketing Content read-only (200 OK),
        //    while remaining strictly blocked (403) from mutations and management actions
        foreach (['salon_staff', 'agent', 'legal_team'] as $viewerRole) {
            $viewerUser = User::factory()->create([
                'name' => "Viewer {$viewerRole}",
                'email' => "viewer.{$viewerRole}@laleen.qa",
                'role' => $viewerRole,
                'permissions' => User::defaultPermissionsForRole($viewerRole),
                'is_active' => true,
            ]);

            $this->actingAs($viewerUser)
                ->get(route('kpi.social-media.index', ['month' => $month]))
                ->assertOk()
                ->assertDontSee('id="socialMediaKpiSettingsModal"', false);

            $this->actingAs($viewerUser)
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

        // 1. Minimalist Level 1 Content Hub renders Monthly Content Calendar card & SMM Hub renders its 3 moved cards
        $hub = $this->actingAs($this->admin)
            ->get(route('kpi.social-media.index', ['month' => $month]))
            ->assertOk()
            ->assertSee('<h1 class="sm-display-title">Content</h1>', false)
            ->assertSee('Manage 30-day Reels and Story schedules for Laleen Beauty Salon and Laleen Rituals.')
            ->assertSee('Monthly Content Calendar')
            ->assertSee('View KPIs')
            ->assertSee('id="socialMediaKpiSettingsModal"', false)
            ->assertSee('name="monthly_videos_target"', false)
            ->assertSee('name="daily_stories_target"', false)
            ->assertDontSee('name="influencers_per_branch_target"', false)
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

        $hub->assertSee(route('kpi.content-calendar.index', ['month' => $month, 'specialist' => $this->specialist->id]));

        $smmHub = $this->actingAs($this->admin)
            ->get(route('marketing.social-media-management.index', ['month' => $month]))
            ->assertOk()
            ->assertSee('<h1 class="sm-display-title">Social Media Management</h1>', false)
            ->assertSee('Manage influencer collaborations, DM &amp; comment checks, and qualified inbound queries.', false);

        foreach (['dm' => 'kpi.social-media.dm-management', 'influencers' => 'kpi.social-media.influencers', 'inbound' => 'kpi.social-media.inbound-queries'] as $routeName) {
            $smmHub->assertSee(route($routeName, ['month' => $month, 'specialist' => $this->socialAgent->id]));
        }

        // 2. All /marketing/content & /marketing/social-media-kpis* aliases return 200 OK for Admin, Editor, and Agent
        foreach ([$this->admin, $this->specialist, $this->socialAgent] as $viewer) {
            foreach ($marketingAliases as $aliasPath) {
                $this->actingAs($viewer)
                    ->get($aliasPath . '?month=' . $month)
                    ->assertOk();
            }
        }

        // 3. All 5 dedicated Level 2 module pages return 200 OK for Admin, Editor, and Agent, with exact folder back-links
        $smmModuleKeys = ['dm', 'influencers', 'inbound'];
        foreach ($moduleRoutes as $key => $routeName) {
            $expectedBackLabel = in_array($key, $smmModuleKeys, true)
                ? '<i class="bx bx-left-arrow-alt"></i> Social Media Management'
                : '<i class="bx bx-left-arrow-alt"></i> Content';

            $adminPage = $this->actingAs($this->admin)
                ->get(route($routeName, ['month' => $month]))
                ->assertOk()
                ->assertSee($expectedBackLabel, false)
                ->assertSee('month=' . $month, false);

            $editorPage = $this->actingAs($this->specialist)
                ->get(route($routeName, ['month' => $month]))
                ->assertOk()
                ->assertSee($expectedBackLabel, false)
                ->assertSee('month=' . $month, false);

            $agentPage = $this->actingAs($this->socialAgent)
                ->get(route($routeName, ['month' => $month]))
                ->assertOk()
                ->assertSee($expectedBackLabel, false)
                ->assertSee('month=' . $month, false);

            if ($key === 'drive') {
                $adminPage->assertSee('id="logDriveAuditModal"', false);
                $editorPage->assertDontSee('id="logDriveAuditModal"', false);
                $agentPage->assertDontSee('id="logDriveAuditModal"', false);
            } elseif ($key === 'dm') {
                $adminPage->assertSee('id="logDmSpotCheckModal"', false);
                $editorPage->assertDontSee('id="logDmSpotCheckModal"', false);
                $agentPage->assertDontSee('id="logDmSpotCheckModal"', false);
            } elseif ($key === 'influencers') {
                $createUrl = route('kpi.social-media.influencers.create', ['month' => $month]);
                $adminPage->assertSee('Add Influencer');
                $agentPage->assertSee($createUrl);
                $editorPage->assertDontSee($createUrl); // Editor is read-only on Influencers!

                $this->actingAs($this->admin)
                    ->get('/marketing/content/influencers/create?month=' . $month)
                    ->assertOk()
                    ->assertSee('New Influencer Collaboration')
                    ->assertDontSee('name="audience_approved_by_management"', false)
                    ->assertDontSee('name="request_date"', false);

                $this->actingAs($this->socialAgent)
                    ->get('/marketing/content/influencers/create?month=' . $month)
                    ->assertOk()
                    ->assertSee('New Influencer Collaboration')
                    ->assertDontSee('name="audience_approved_by_management"', false)
                    ->assertDontSee('name="request_date"', false);

                $this->actingAs($this->specialist)
                    ->get('/marketing/content/influencers/create?month=' . $month)
                    ->assertForbidden();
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
                'specialist_id' => $this->socialAgent->id,
                'platforms_checked' => ['instagram', 'tiktok'],
                'replied_within_15_min' => 1,
                'routed_to_whatsapp_100' => 1,
            ])
            ->assertRedirect(route('kpi.social-media.dm-management', ['month' => $month, 'specialist' => $this->socialAgent->id]));

        $this->actingAs($this->socialAgent)
            ->post(route('kpi.social-media.influencers.store'), [
                'month_key' => $month,
                'branch' => 'old_airport',
                'influencer_name' => 'Reem Beauty',
                'platform' => 'instagram',
            ])
            ->assertRedirect(route('kpi.social-media.influencers', ['month' => $month]));

        // 6. Executive KPI Dashboard cards deep-link directly to the 3 Editor routes and 3 Agent routes
        $execResp = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $month]))
            ->assertOk();
        $vms = $execResp->viewData('scorecardViewModels');

        $editorUrls = array_column($vms['sm_editor_' . $this->specialist->id]['cards'], 'tag_url');
        $this->assertSame([
            route('kpi.content-calendar.index', ['month' => $month, 'specialist' => $this->specialist->id, 'brand' => \App\Support\ContentCalendarBrand::SALON]),
            route('kpi.content-calendar.index', ['month' => $month, 'specialist' => $this->specialist->id, 'brand' => \App\Support\ContentCalendarBrand::RITUALS]),
        ], $editorUrls);

        $agentUrls = array_column($vms['sm_agent_' . $this->socialAgent->id]['cards'], 'tag_url');
        $this->assertSame([
            route('kpi.social-media.inbound-queries', ['month' => $month, 'specialist' => $this->socialAgent->id]),
            route('kpi.social-media.influencers', ['month' => $month, 'specialist' => $this->socialAgent->id]),
            route('kpi.social-media.dm-management', ['month' => $month, 'specialist' => $this->socialAgent->id]),
        ], $agentUrls);

        // 7. Other authenticated roles (including salon_staff) get 200 OK across all 5 Level 2 routes in read-only mode
        $viewer = User::factory()->create([
            'name' => 'Salon Viewer',
            'email' => 'viewer.l2@laleen.qa',
            'role' => 'salon_staff',
            'permissions' => User::defaultPermissionsForRole('salon_staff'),
            'is_active' => true,
        ]);
        foreach ($moduleRoutes as $routeName) {
            $this->actingAs($viewer)
                ->get(route($routeName, ['month' => $month]))
                ->assertOk()
                ->assertDontSee('id="logDriveAuditModal"', false)
                ->assertDontSee('id="logDmSpotCheckModal"', false);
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

        // 1. Both `/marketing` and `/kpis/marketing` render EXACTLY 3 top-level folder cards for Admin;
        //    Social Media Editor sees `Content`, Social Media Agent sees `Social Media Management` (neither sees `Ads`!)
        foreach (['/marketing', route('kpi.marketing.index')] as $marketingUrl) {
            $mktResp = $this->actingAs($this->admin)
                ->get($marketingUrl)
                ->assertOk()
                ->assertSee('Manage content production, social media management, and paid advertising campaigns.')
                ->assertSee('Content')
                ->assertSee('Social Media Management')
                ->assertSee('Ads')
                ->assertSee(route('kpi.social-media.index'), false)
                ->assertSee(route('marketing.social-media-management.index'), false)
                ->assertSee(route('marketing.ads.index'), false)
                ->assertDontSee('Ads Conversion Report')
                ->assertDontSee('Monthly Ads Plan')
                ->assertDontSee('Weekly Content Calendar')
                ->assertDontSee(route('kpi.content-calendar.index'), false);

            $this->assertSame(3, substr_count($mktResp->getContent(), 'mkt-pillar-card"'));
        }

        $editorMkt = $this->actingAs($this->specialist)
            ->get('/marketing')
            ->assertOk()
            ->assertSee('Content')
            ->assertDontSee(route('marketing.social-media-management.index'), false)
            ->assertDontSee(route('marketing.ads.index'), false);
        $this->assertSame(1, substr_count($editorMkt->getContent(), 'mkt-pillar-card"'));

        $agentMkt = $this->actingAs($this->socialAgent)
            ->get('/marketing')
            ->assertOk()
            ->assertSee('Social Media Management')
            ->assertSee(route('marketing.social-media-management.index'), false)
            ->assertDontSee(route('kpi.social-media.index'), false)
            ->assertDontSee(route('marketing.ads.index'), false);
        $this->assertSame(1, substr_count($agentMkt->getContent(), 'mkt-pillar-card"'));

        // 2. `/marketing/ads` hub loads (`200 OK`) for Admin & Ops Manager, and blocks Editor, Agent, and unauthorized roles (`403`)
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

        foreach ([$this->specialist, $this->socialAgent] as $blockedSmUser) {
            $this->actingAs($blockedSmUser)->get('/marketing/ads')->assertForbidden();
            $this->actingAs($blockedSmUser)->get(route('kpi.ads.index'))->assertForbidden();
            $this->actingAs($blockedSmUser)->get(route('kpi.ads-plan.index'))->assertForbidden();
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

        // 4. Content Hub renders ONLY its 3 content-production cards, and Social Media Management Hub renders its 3 moved cards;
        //    underlying Editor (45+35+20=100) and Agent (45+30+25=100) scorecards each total 100%
        foreach ([
            '/marketing/content?month=' . $month,
            '/marketing/social-media-kpis?month=' . $month,
            route('kpi.social-media.index', ['month' => $month]),
        ] as $hubUrl) {
            $hubResp = $this->actingAs($this->admin)
                ->get($hubUrl)
                ->assertOk()
                ->assertSee('<h1 class="sm-display-title">Content</h1>', false)
                ->assertSee('Manage 30-day Reels and Story schedules for Laleen Beauty Salon and Laleen Rituals.')
                ->assertSee('Monthly Content Calendar')
                ->assertSee('Laleen Beauty Salon')
                ->assertSee('Laleen Rituals')
                ->assertDontSee('Graphic Posts')
                ->assertDontSee('Asset Management')
                ->assertDontSee('Influencer Collaborations')
                ->assertDontSee('DM &amp; Comment Management', false)
                ->assertDontSee('Qualified Inbound Queries')
                ->assertSee('Salon')
                ->assertSee('Rituals')
                ->assertSee('View KPIs')
                ->assertSee(route('kpi.content-calendar.index', ['month' => $month, 'specialist' => $this->specialist->id]))
                ->assertDontSee('Underperforming')
                ->assertDontSee('/ 100')
                ->assertDontSee('KPI 1')
                ->assertDontSee('KPI 2')
                ->assertDontSee('Planner &middot; Feeds KPI 2', false)
                ->assertDontSee('Content Plan &amp; Offer Graphics', false);

            $this->assertSame(1, substr_count($hubResp->getContent(), 'class="sm-ws-card sm-ws-featured"'));

            $scorecard = $hubResp->viewData('scorecard');
            $this->assertCount(2, $scorecard['editor_scorecard']['pillars']);
            $this->assertSame(100, array_sum(array_column($scorecard['editor_scorecard']['pillars'], 'weight')));
            $this->assertCount(3, $scorecard['agent_scorecard']['pillars']);
            $this->assertSame(100, array_sum(array_column($scorecard['agent_scorecard']['pillars'], 'weight')));
            $this->assertSame(100, $scorecard['total_weight']);
        }

        foreach ([
            '/marketing/social-media-management?month=' . $month,
            '/kpis/social-media-management?month=' . $month,
        ] as $smmUrl) {
            $smmResp = $this->actingAs($this->admin)
                ->get($smmUrl)
                ->assertOk()
                ->assertSee('<h1 class="sm-display-title">Social Media Management</h1>', false)
                ->assertSee('Manage influencer collaborations, DM &amp; comment checks, and qualified inbound queries.', false)
                ->assertSee('Influencer Collaborations')
                ->assertSee('DM &amp; Comment Management', false)
                ->assertSee('Qualified Inbound Queries')
                ->assertDontSee('Weekly Content Calendar')
                ->assertDontSee('Graphic Posts')
                ->assertDontSee('Asset Management')
                ->assertSee('View KPIs');

            $this->assertSame(3, substr_count($smmResp->getContent(), 'sm-ws-card"'));
        }

        // 5. Graphic Posts module page renders calm workspace header + Monthly Content Calendar shortcut
        foreach (['/marketing/content/graphic-posts?month=' . $month, route('kpi.social-media.content-execution', ['month' => $month])] as $gpUrl) {
            $this->actingAs($this->specialist)
                ->get($gpUrl)
                ->assertOk()
                ->assertSee('<h1 class="sm-display-title">Graphic Posts</h1>', false)
                ->assertSee('<i class="bx bx-left-arrow-alt"></i> Content', false)
                ->assertSee('Monthly Content Calendar')
                ->assertSee(route('kpi.content-calendar.index', ['month' => $month]))
                ->assertDontSee('KPI 2')
                ->assertDontSee('/ 25 pts');
        }

        // 6. Monthly Content Calendar loads cleanly (`200 OK`) for Admin, Ops Manager, Editor, and Agent with `← Content` back link
        foreach ([$this->admin, $this->opsManager, $this->specialist, $this->socialAgent] as $allowedUser) {
            foreach ([route('kpi.content-calendar.index', ['month' => $month]), '/marketing/social-media-kpis/content-calendar?month=' . $month] as $calUrl) {
                $this->actingAs($allowedUser)
                    ->get($calUrl)
                    ->assertOk()
                    ->assertSee('Monthly Content Calendar')
                    ->assertSee('Content')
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

        // 4. Graphic Posts logs are retired from the Executive KPI Dashboard Editor scorecard,
        //    which now scores strictly 50% Laleen Beauty Salon + 50% Laleen Rituals Content Plans
        $service = app(SocialMediaKpiScoreService::class);
        $editorCard = $service->buildEditorScorecard($month, $this->specialist);
        $this->assertSame(['laleen_beauty_salon', 'laleen_rituals'], array_keys($editorCard['pillars']));
        $this->assertArrayNotHasKey('graphic_posts', $editorCard['pillars']);
        $this->assertArrayNotHasKey('drive_audits', $editorCard['pillars']);

        $execResp = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => $month]))
            ->assertOk();
        $editorVm = $execResp->viewData('scorecardViewModels')['sm_editor_' . $this->specialist->id];
        $this->assertCount(2, $editorVm['cards']);
        $this->assertSame('Laleen Beauty Salon Content Plan', $editorVm['cards'][0]['label']);
        $this->assertSame('Laleen Rituals Content Plan', $editorVm['cards'][1]['label']);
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

        // Legacy Graphic Posts workspace stats reflect 1/2 on-time & zero-error = 50.0%,
        // while Editor KPI scorecard remains strictly 50/50 Dual-Brand Content Plans (zero graphic_posts pillar)
        $midWorkspace = app(SocialMediaKpiScoreService::class)->buildForMonth($month, $this->specialist);
        $p2Mid = $midWorkspace['pillars']['graphic_posts'];
        $this->assertSame(2, $p2Mid['graphic_requests_total']);
        $this->assertSame(1, $p2Mid['graphic_requests_on_time_error_free']);
        $this->assertEquals(50.0, $p2Mid['graphics_accuracy_pct']);
        $this->assertArrayNotHasKey('graphic_posts', $midWorkspace['editor_scorecard']['pillars']);

        // Social Media Agent can view Graphic Posts & preview files read-only, sees NO Upload & Complete, and receives 403 on mutations
        $this->actingAs($this->socialAgent)
            ->get(route('kpi.social-media.content-execution', ['month' => $month]))
            ->assertOk()
            ->assertSee('Brazilian Keratin Treatment')
            ->assertDontSee('id="uploadCompleteGraphicModal"', false)
            ->assertDontSee('id="requestGraphicPostModal"', false);
        $this->actingAs($this->socialAgent)
            ->get(route('kpi.social-media.graphic-posts.file', ['graphicRequest' => $req1->id, 'index' => 0]))
            ->assertOk();
        $this->actingAs($this->socialAgent)
            ->post(route('kpi.social-media.graphic-posts.complete', $req1), [
                'graphic_files' => [UploadedFile::fake()->image('agent-blocked.png')],
            ])
            ->assertForbidden();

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

        // 6c. Other authenticated roles (`salon_staff`, `agent`, `legal_team`) can view uploaded graphic previews (200 OK)
        //     without triggering broken image 403s, while remaining strictly blocked (403) from deleting graphic requests
        foreach (['salon_staff', 'agent', 'legal_team'] as $viewerRole) {
            $viewer = User::factory()->create([
                'name' => "Viewer GP {$viewerRole}",
                'email' => "viewer.gp.{$viewerRole}@laleen.qa",
                'role' => $viewerRole,
                'permissions' => User::defaultPermissionsForRole($viewerRole),
                'is_active' => true,
            ]);

            $this->actingAs($viewer)
                ->get(route('kpi.social-media.graphic-posts.file', ['graphicRequest' => $req1->id, 'index' => 0]))
                ->assertOk();

            $this->actingAs($viewer)
                ->delete(route('kpi.social-media.graphic-posts.destroy', $req1))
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

    public function test_asset_management_simplified_summary_bar_48h_rule_and_auto_derived_pass_fail(): void
    {
        $month = '2026-11';

        // 1. Empty month (0 checks) renders plain-English Total Checks / Passed / Failed bar cleanly
        $this->actingAs($this->admin)
            ->get(route('kpi.social-media.asset-management', ['month' => $month]))
            ->assertOk()
            ->assertSee('Total Checks')
            ->assertSee('Passed')
            ->assertSee('Failed')
            ->assertSee('logged in November 2026')
            ->assertSee('no checks logged yet')
            ->assertSee('all checks passed')
            ->assertDontSee('48h Filing SLA')
            ->assertDontSee('48h SLA');

        // 2. Logging with within_48h_sla = true and unfiled_clips_count = 0 => auto-saves passed = true
        $this->actingAs($this->admin)
            ->post(route('kpi.social-media.drive-audits.store'), [
                'audit_date' => '2026-11-06',
                'specialist_id' => $this->specialist->id,
                'within_48h_sla' => '1',
                'unfiled_clips_count' => 0,
                'notes' => 'All raw clips organized neatly.',
            ])
            ->assertRedirect(route('kpi.social-media.asset-management', ['month' => $month, 'specialist' => $this->specialist->id]));

        $passAudit = SocialMediaDriveAudit::whereDate('audit_date', '2026-11-06')->firstOrFail();
        $this->assertTrue($passAudit->passed);
        $this->assertTrue($passAudit->within_48h_sla);
        $this->assertSame(0, $passAudit->unfiled_clips_count);

        // 3. Logging with unfiled_clips_count > 0 MUST save passed = false (even if caller tampers passed = 1!)
        $this->actingAs($this->admin)
            ->post(route('kpi.social-media.drive-audits.store'), [
                'audit_date' => '2026-11-13',
                'specialist_id' => $this->specialist->id,
                'passed' => '1',
                'within_48h_sla' => '1',
                'unfiled_clips_count' => 4,
                'notes' => '4 raw clips left in Downloads.',
            ])
            ->assertRedirect();

        $unfiledFailAudit = SocialMediaDriveAudit::whereDate('audit_date', '2026-11-13')->firstOrFail();
        $this->assertFalse($unfiledFailAudit->passed);
        $this->assertSame(4, $unfiledFailAudit->unfiled_clips_count);

        // 4. Logging with within_48h_sla = false and 0 unfiled clips MUST also save passed = false
        $this->actingAs($this->opsManager)
            ->post(route('kpi.social-media.drive-audits.store'), [
                'audit_date' => '2026-11-20',
                'specialist_id' => $this->specialist->id,
                'passed' => '1',
                'within_48h_sla' => '0',
                'unfiled_clips_count' => 0,
                'notes' => 'Uploaded 3 days late.',
            ])
            ->assertRedirect();

        $lateFailAudit = SocialMediaDriveAudit::whereDate('audit_date', '2026-11-20')->firstOrFail();
        $this->assertFalse($lateFailAudit->passed);
        $this->assertFalse($lateFailAudit->within_48h_sla);

        // 5. Populated month renders 3 Total Checks, 1 Passed (33% · organized within 48h), 2 Failed (4 unfiled clips), 48h Rule header, and Within 48h / Late labels
        $this->actingAs($this->admin)
            ->get(route('kpi.social-media.asset-management', ['month' => $month]))
            ->assertOk()
            ->assertSee('Total Checks')
            ->assertSee('33% &middot; organized within 48h', false)
            ->assertSee('4 unfiled clips')
            ->assertSee('<th>48h Rule</th>', false)
            ->assertSee('Within 48h')
            ->assertSee('Late')
            ->assertDontSee('Missed 48h')
            ->assertDontSee('48h SLA');
    }

    public function test_influencer_six_section_collaboration_form_approval_workflow_brief_kpi4_and_rbac(): void
    {
        $month = '2026-11';

        // Seed live CRM service categories & services with exact QAR prices
        $nailsCat = ServiceCategory::create(['name' => 'Nails']);
        $hairCat = ServiceCategory::create(['name' => 'Hair']);
        $browsCat = ServiceCategory::create(['name' => 'Brows']);

        $svcNails = Service::create([
            'name' => 'Russian Manicure + Gel Polish',
            'category_id' => $nailsCat->id,
            'duration' => 60,
            'price' => 280.00,
        ]);
        $svcHair = Service::create([
            'name' => 'Keratin Hair Spa',
            'category_id' => $hairCat->id,
            'duration' => 120,
            'price' => 420.50,
        ]);
        $svcBrows = Service::create([
            'name' => 'Classic Brow Lamination',
            'category_id' => $browsCat->id,
            'duration' => 45,
            'price' => 150.00,
        ]);

        // 1. Form renders read-only Social Media Agent coordinator (even when Admin opens it!), NO request_date input, NO approve-immediately checkbox, and live CRM services
        $this->actingAs($this->admin)
            ->get('/marketing/content/influencers/create?month=' . $month)
            ->assertOk()
            ->assertSee('Influencer Collaboration Form')
            ->assertSee('Laila Al-Kuwari')
            ->assertSee('Social Media Agent')
            ->assertSee('Influencer Profile')
            ->assertSee('Scheduling &amp; Location', false)
            ->assertSee('The Exchange (Collaboration Terms)')
            ->assertSee('Content Strategy & Deliverables')
            ->assertSee('Production & Quality Details')
            ->assertSee('Expected Results & Timeline')
            ->assertSee('Russian Manicure + Gel Polish')
            ->assertSee('Keratin Hair Spa')
            ->assertSee('@laleenbeautysalon')
            ->assertDontSee('name="request_date"', false)
            ->assertDontSee('name="audience_approved_by_management"', false)
            ->assertDontSee('Approve immediately upon submission');

        // 2. Admin submits a complete 6-section form (even attempting client-tampered coordinator_name, request_date, total QAR, and instant approval):
        //    - Coordinator & specialist_id auto-bind to the active Social Media Agent (`Laila Al-Kuwari`, NOT `Afnan Admin` or `Maya Al-Mansoor`)
        //    - request_date auto-stamps today in Asia/Qatar (`2026-11-20`)
        //    - Services 1-3 resolve from CRM `services` and total QAR is computed server-side (`280 + 420.50 + 150 = 850.50`)
        //    - ALWAYS starts as `pending_approval` with `audience_approved_by_management = false`
        $storeResp = $this->actingAs($this->admin)
            ->post(route('kpi.social-media.influencers.store'), [
                '_redirect' => 'show',
                'month_key' => $month,
                'coordinator_name' => 'Afnan Admin Tamper',
                'request_date' => '2025-01-01',
                'audience_approved_by_management' => '1',
                'approval_status' => 'approved',
                'influencer_name' => 'Hessa Al-Thani',
                'handle' => '@hessabeautyqa',
                'platform' => 'instagram',
                'follower_engagement' => '85K / 4.2% ER',
                'branch' => 'old_airport',
                'visit_date' => '2026-11-22',
                'arrival_time' => '15:30',
                'estimated_duration' => '2.5 hours',
                'service_1_id' => $svcNails->id,
                'service_2_id' => $svcHair->id,
                'service_3_id' => $svcBrows->id,
                'estimated_services_value_qar' => '99999',
                'primary_focus' => 'Luxury Winter Hair & Nails Glow-Up',
                'video_type' => 'Before & After Reveal',
                'reels_tiktoks_qty' => '2 Reels',
                'stories_qty' => '6 Stories',
                'static_posts_qty' => '1 Carousel',
                'filming_by' => 'Our Content Creator / In-house',
                'equipment_expectations' => 'High-Quality Smartphone',
                'lighting_needs' => 'VIP corner ring light + natural window light',
                'expected_live_date' => '2026-11-24',
                'required_tags_mentions' => '@laleenbeautysalon #LaleenQatar',
                'expected_results_kpi' => 'Direct Bookings',
                'receive_raw_footage' => 'Yes',
                'tracked_link_or_code' => 'HESSA20',
                'notes' => 'VIP corner suite reserved; serve Arabic coffee on arrival.',
            ]);

        $collab = SocialMediaInfluencerCollab::where('influencer_name', 'Hessa Al-Thani')->firstOrFail();
        $storeResp->assertRedirect(route('kpi.social-media.influencers.show', $collab));

        // Server-enforced invariants
        $this->assertSame($this->socialAgent->id, $collab->specialist_id);
        $this->assertSame('Laila Al-Kuwari', $collab->coordinator_name);
        $this->assertSame('2026-11-20', $collab->request_date->toDateString());
        $this->assertSame(SocialMediaInfluencerCollab::APPROVAL_PENDING, $collab->approval_status);
        $this->assertFalse($collab->audience_approved_by_management);
        $this->assertNull($collab->approved_by);
        $this->assertNull($collab->approved_at);
        $this->assertFalse($collab->is_qualified);

        // Exact CRM service IDs, names & server-summed QAR total (280 + 420.50 + 150 = 850.50)
        $this->assertSame($svcNails->id, $collab->service_1_id);
        $this->assertSame($svcHair->id, $collab->service_2_id);
        $this->assertSame($svcBrows->id, $collab->service_3_id);
        $this->assertSame('Russian Manicure + Gel Polish', $collab->service_1);
        $this->assertSame('Keratin Hair Spa', $collab->service_2);
        $this->assertSame('Classic Brow Lamination', $collab->service_3);
        $this->assertSame('850.50', number_format((float) $collab->estimated_services_value_qar, 2, '.', ''));

        // Branch Brief WhatsApp formatter includes branch, date/time, services, and filming team
        $briefText = $collab->branchBriefText();
        $this->assertStringContainsString('Hessa Al-Thani', $briefText);
        $this->assertStringContainsString('Old Airport', $briefText);
        $this->assertStringContainsString('Russian Manicure + Gel Polish', $briefText);

        // List page shows the new submission and counts it in Pending Approvals
        $this->actingAs($this->admin)
            ->get(route('kpi.social-media.influencers', ['month' => $month]))
            ->assertOk()
            ->assertSee('Pending Approvals')
            ->assertSee('Hessa Al-Thani')
            ->assertSee('@hessabeautyqa')
            ->assertSee('Pending Approval')
            ->assertSee('View Brief');

        // Brief detail view while `pending_approval`:
        $pendingBrief = $this->actingAs($this->admin)
            ->get('/marketing/content/influencers/' . $collab->id)
            ->assertOk()
            ->assertSee('Hessa Al-Thani')
            ->assertSee('Laila Al-Kuwari')
            ->assertSee('20 Nov 2026')
            ->assertSee('Russian Manicure + Gel Polish')
            ->assertSee('QAR 850.50')
            ->assertSee('1. Approval')
            ->assertSee('2. Deliverables')
            ->assertSee('3. Qualified')
            ->assertSee('Pending your review before scheduling the branch visit.')
            ->assertSee('Request Changes')
            ->assertSee('Decline')
            ->assertDontSee('Approve Step 1')
            ->assertDontSee('Approve Collaboration')
            ->assertDontSee('Copy Branch Brief')
            ->assertDontSee('name="live_post_url"', false)
            ->assertDontSee('name="drive_folder_url"', false);

        $this->assertSame(1, substr_count($pendingBrief->getContent(), 'name="decision" value="approve"'));

        // Submitting deliverables while `pending_approval` is strictly rejected server-side (422)
        $this->actingAs($this->socialAgent)
            ->patch(route('kpi.social-media.influencers.update', $collab), [
                '_redirect' => 'show',
                '_deliverables_submit' => '1',
                'live_post_url' => 'https://instagram.com/reel/too-early',
            ])
            ->assertUnprocessable();

        $this->actingAs($this->admin)
            ->patch(route('kpi.social-media.influencers.update', $collab), [
                '_redirect' => 'show',
                '_deliverables_submit' => '1',
                'drive_folder_url' => 'https://drive.google.com/drive/folders/too-early',
            ])
            ->assertUnprocessable();

        $collab->refresh();
        $this->assertNull($collab->live_post_url);
        $this->assertNull($collab->drive_folder_url);
        $this->assertFalse($collab->posted_within_72h_with_link);
        $this->assertFalse($collab->clean_video_saved_to_drive);

        // 3. Social Media Agent, Social Media Editor, AND Operations Manager ALL receive 403 on ALL approval actions & see quiet waiting bar
        foreach ([$this->socialAgent, $this->specialist, $this->opsManager] as $nonAdmin) {
            $this->actingAs($nonAdmin)
                ->get(route('kpi.social-media.influencers.show', $collab))
                ->assertOk()
                ->assertSee('Submitted on 20 Nov 2026. Waiting for Admin approval.')
                ->assertDontSee('name="decision" value="approve"', false)
                ->assertDontSee('Request Changes')
                ->assertDontSee('Copy Branch Brief')
                ->assertDontSee('name="live_post_url"', false)
                ->assertDontSee('name="drive_folder_url"', false);

            $this->actingAs($nonAdmin)
                ->post(route('kpi.social-media.influencers.decision', $collab), [
                    'decision' => 'approve',
                ])
                ->assertForbidden();

            $this->actingAs($nonAdmin)
                ->post(route('kpi.social-media.influencers.decision', $collab), [
                    'decision' => 'request_changes',
                    'approval_notes' => 'Should fail',
                ])
                ->assertForbidden();

            $this->actingAs($nonAdmin)
                ->post(route('kpi.social-media.influencers.decision', $collab), [
                    'decision' => 'decline',
                ])
                ->assertForbidden();

            $this->actingAs($nonAdmin)
                ->post(route('kpi.social-media.influencers.decision', $collab), [
                    'decision' => 'reopen',
                ])
                ->assertForbidden();

            $this->actingAs($nonAdmin)
                ->patch(route('kpi.social-media.influencers.approve', $collab), [
                    'audience_approved_by_management' => 1,
                ])
                ->assertForbidden();

            $this->actingAs($nonAdmin)
                ->patch(route('kpi.social-media.influencers.update', $collab), [
                    'approval_status' => 'approved',
                ])
                ->assertForbidden();
        }

        // 4. Admin requests changes -> Agent edits & resubmits -> resets to pending_approval; Editor stays strictly read-only (`403`)
        $this->actingAs($this->admin)
            ->post(route('kpi.social-media.influencers.decision', $collab), [
                'decision' => 'request_changes',
                'approval_notes' => 'Please keep to 2 services only.',
            ])
            ->assertRedirect(route('kpi.social-media.influencers.show', $collab));

        $collab->refresh();
        $this->assertSame(SocialMediaInfluencerCollab::APPROVAL_CHANGES, $collab->approval_status);
        $this->assertFalse($collab->audience_approved_by_management);
        $this->assertSame('Please keep to 2 services only.', $collab->approval_notes);

        $this->actingAs($this->socialAgent)
            ->get(route('kpi.social-media.influencers.show', $collab))
            ->assertOk()
            ->assertSee('Please keep to 2 services only.')
            ->assertSee('Edit &amp; Resubmit', false)
            ->assertDontSee('name="live_post_url"', false);

        // Social Media Editor cannot edit or resubmit Influencer briefs (`403`)
        $this->actingAs($this->specialist)
            ->get(route('kpi.social-media.influencers.edit', $collab))
            ->assertForbidden();

        // Edit page for Agent does NOT show request_date or approve-immediately inputs
        $this->actingAs($this->socialAgent)
            ->get(route('kpi.social-media.influencers.edit', $collab))
            ->assertOk()
            ->assertSee('Edit Collaboration Brief')
            ->assertDontSee('name="request_date"', false)
            ->assertDontSee('name="audience_approved_by_management"', false);

        Carbon::setTestNow(Carbon::parse('2026-11-21 10:00:00', 'Asia/Qatar'));

        $this->actingAs($this->socialAgent)
            ->put(route('kpi.social-media.influencers.update', $collab), [
                '_form_edit' => '1',
                '_redirect' => 'show',
                'request_date' => '2026-12-31',
                'influencer_name' => 'Hessa Al-Thani',
                'handle' => '@hessabeautyqa',
                'platform' => 'instagram',
                'branch' => 'old_airport',
                'visit_date' => '2026-11-22',
                'service_1_id' => $svcNails->id,
                'service_2_id' => $svcHair->id,
                'service_3_id' => '',
                'estimated_services_value_qar' => '1',
            ])
            ->assertRedirect(route('kpi.social-media.influencers.show', $collab));

        $collab->refresh();
        $this->assertSame(SocialMediaInfluencerCollab::APPROVAL_PENDING, $collab->approval_status);
        $this->assertSame('2026-11-20', $collab->request_date->toDateString());
        $this->assertSame('Laila Al-Kuwari', $collab->coordinator_name);
        $this->assertNull($collab->service_3_id);
        $this->assertNull($collab->service_3);
        $this->assertSame('700.50', number_format((float) $collab->estimated_services_value_qar, 2, '.', ''));

        // 5. Admin approves collaboration -> Agent sees Copy Branch Brief & Deliverables card, brief editing locked (403); Editor views read-only (no deliverable inputs)
        $this->actingAs($this->admin)
            ->post(route('kpi.social-media.influencers.decision', $collab), [
                'decision' => 'approve',
            ])
            ->assertRedirect(route('kpi.social-media.influencers.show', $collab));

        $collab->refresh();
        $this->assertSame(SocialMediaInfluencerCollab::APPROVAL_APPROVED, $collab->approval_status);
        $this->assertTrue($collab->audience_approved_by_management);
        $this->assertSame($this->admin->id, $collab->approved_by);
        $this->assertNotNull($collab->approved_at);

        $this->actingAs($this->socialAgent)
            ->get(route('kpi.social-media.influencers.show', $collab))
            ->assertOk()
            ->assertSee('Copy Branch Brief')
            ->assertSee('Deliverables')
            ->assertSee('name="live_post_url"', false)
            ->assertSee('name="drive_folder_url"', false)
            ->assertSee('Save Deliverables')
            ->assertDontSee('Pending your review')
            ->assertDontSee('name="decision" value="approve"', false);

        // Editor views approved brief read-only (NO deliverable inputs, `403` on deliverable submit)
        $this->actingAs($this->specialist)
            ->get(route('kpi.social-media.influencers.show', $collab))
            ->assertOk()
            ->assertSee('Deliverables')
            ->assertDontSee('name="live_post_url"', false)
            ->assertDontSee('name="drive_folder_url"', false);
        $this->actingAs($this->specialist)
            ->patch(route('kpi.social-media.influencers.update', $collab), [
                '_deliverables_submit' => '1',
                'live_post_url' => 'https://instagram.com/reel/blocked-editor',
            ])
            ->assertForbidden();

        // Agent is blocked from editing brief details once approved (both GET edit & PATCH brief fields -> 403)
        $this->actingAs($this->socialAgent)
            ->get(route('kpi.social-media.influencers.edit', $collab))
            ->assertForbidden();

        $this->actingAs($this->socialAgent)
            ->patch(route('kpi.social-media.influencers.update', $collab), [
                'service_1_id' => $svcBrows->id,
            ])
            ->assertForbidden();

        // 6. Agent saves Live Post URL first (auto-marks Step 2), then saves Drive Folder URL (auto-marks Step 3 -> Completed & Qualified, feeds Agent's 30% Influencer KPI!)
        $this->actingAs($this->socialAgent)
            ->patch(route('kpi.social-media.influencers.update', $collab), [
                '_redirect' => 'show',
                '_deliverables_submit' => '1',
                'live_post_url' => 'https://instagram.com/reel/laleen-hessa-123',
                'drive_folder_url' => '',
            ])
            ->assertRedirect(route('kpi.social-media.influencers.show', $collab));

        $collab->refresh();
        $this->assertTrue($collab->posted_within_72h_with_link);
        $this->assertFalse($collab->clean_video_saved_to_drive);
        $this->assertFalse($collab->is_qualified);

        $this->actingAs($this->socialAgent)
            ->patch(route('kpi.social-media.influencers.update', $collab), [
                '_redirect' => 'show',
                '_deliverables_submit' => '1',
                'live_post_url' => 'https://instagram.com/reel/laleen-hessa-123',
                'drive_folder_url' => 'https://drive.google.com/drive/folders/hessa-raw-clips',
            ])
            ->assertRedirect(route('kpi.social-media.influencers.show', $collab));

        $collab->refresh();
        $this->assertTrue($collab->is_qualified);
        $this->assertSame(3, $collab->completedStepsCount());
        $this->assertSame('700.50', number_format((float) $collab->estimated_services_value_qar, 2, '.', ''));
        $this->assertSame('https://instagram.com/reel/laleen-hessa-123', $collab->live_post_url);
        $this->assertSame('https://drive.google.com/drive/folders/hessa-raw-clips', $collab->drive_folder_url);

        // Completed brief renders single-row emerald confirmation bar with clickable links & Edit Links toggle for Agent
        $this->actingAs($this->socialAgent)
            ->get(route('kpi.social-media.influencers.show', $collab))
            ->assertOk()
            ->assertSee('Completed')
            ->assertSee('Live Post')
            ->assertSee('Drive Folder')
            ->assertSee('Edit Links');

        // Verify SocialMediaKpiScoreService scores this exact qualified collaboration cleanly (1/4 = 25% = 7.5 / 30 pts)
        $scoreService = app(SocialMediaKpiScoreService::class);
        $kpi = $scoreService->buildAgentScorecard($month, $this->socialAgent)['pillars']['influencers'];
        $this->assertSame(1, $kpi['old_airport_qualified']);
        $this->assertSame(1, $kpi['qualified_capped']);
        $this->assertEquals(25.0, $kpi['pct']);
        $this->assertEquals(7.5, $kpi['points']);

        // 7. Strict Admin-only delete lock once approved: Agent, Editor, AND Operations Manager receive 403; delete UI hidden for Ops Manager
        $this->actingAs($this->socialAgent)
            ->delete(route('kpi.social-media.influencers.destroy', $collab))
            ->assertForbidden();

        $this->actingAs($this->specialist)
            ->delete(route('kpi.social-media.influencers.destroy', $collab))
            ->assertForbidden();

        $this->actingAs($this->opsManager)
            ->delete(route('kpi.social-media.influencers.destroy', $collab))
            ->assertForbidden();

        $this->actingAs($this->opsManager)
            ->get(route('kpi.social-media.influencers.show', $collab))
            ->assertOk()
            ->assertDontSee('aria-label="Delete collaboration"', false);

        $this->assertDatabaseHas('social_media_influencer_collabs', ['id' => $collab->id]);

        // Admin CAN permanently delete the approved collaboration
        $this->actingAs($this->admin)
            ->delete(route('kpi.social-media.influencers.destroy', $collab))
            ->assertRedirect(route('kpi.social-media.influencers', ['month' => $month, 'specialist' => $this->socialAgent->id]));

        $this->assertDatabaseMissing('social_media_influencer_collabs', ['id' => $collab->id]);

        // 8. Admin can Decline & Reopen a pending brief (Ops Manager blocked with 403), keeping declined strictly unqualified (0 KPI credit)
        $declinedCollab = SocialMediaInfluencerCollab::create([
            'month_key' => $month,
            'specialist_id' => $this->socialAgent->id,
            'branch' => 'wakrah',
            'influencer_name' => 'Off-Audience Account',
            'handle' => '@offaudience',
            'platform' => 'tiktok',
            'approval_status' => SocialMediaInfluencerCollab::APPROVAL_PENDING,
            'posted_within_72h_with_link' => true,
            'clean_video_saved_to_drive' => true,
            'created_by' => $this->socialAgent->id,
        ]);

        $this->actingAs($this->opsManager)
            ->post(route('kpi.social-media.influencers.decision', $declinedCollab), [
                'decision' => 'decline',
            ])
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->post(route('kpi.social-media.influencers.decision', $declinedCollab), [
                'decision' => 'decline',
                'approval_notes' => 'Audience is outside Qatar target demographics.',
            ])
            ->assertRedirect(route('kpi.social-media.influencers.show', $declinedCollab));

        $declinedCollab->refresh();
        $this->assertSame(SocialMediaInfluencerCollab::APPROVAL_DECLINED, $declinedCollab->approval_status);
        $this->assertFalse($declinedCollab->audience_approved_by_management);
        $this->assertFalse($declinedCollab->is_qualified);
        $this->assertSame(0, $scoreService->buildAgentScorecard($month, $this->socialAgent)['pillars']['influencers']['qualified_capped']);

        // Declined brief shows Reopen for Review to Admin only
        $this->actingAs($this->admin)
            ->get(route('kpi.social-media.influencers.show', $declinedCollab))
            ->assertOk()
            ->assertSee('Audience is outside Qatar target demographics.')
            ->assertSee('Reopen for Review')
            ->assertDontSee('name="live_post_url"', false);

        $this->actingAs($this->admin)
            ->post(route('kpi.social-media.influencers.decision', $declinedCollab), [
                'decision' => 'reopen',
            ])
            ->assertRedirect(route('kpi.social-media.influencers.show', $declinedCollab));
        $this->assertSame(SocialMediaInfluencerCollab::APPROVAL_PENDING, $declinedCollab->fresh()->approval_status);
    }

    public function test_influencer_coordinator_dropdown_for_multiple_agents_and_empty_state_when_zero_agents(): void
    {
        $month = '2026-11';

        // 1. Multiple active Social Media Agents -> form renders dropdown restricted ONLY to those agents (never Admin/Ops Manager/Editor)
        $secondAgent = User::factory()->create([
            'name' => 'Salma Social Agent',
            'email' => 'salma.agent@laleen.qa',
            'role' => 'social_media_agent',
            'permissions' => User::defaultPermissionsForRole('social_media_agent'),
            'is_active' => true,
        ]);

        $this->actingAs($this->admin)
            ->get(route('kpi.social-media.influencers.create', ['month' => $month]))
            ->assertOk()
            ->assertSee('<select id="f_coordinator" name="specialist_id"', false)
            ->assertSee('Laila Al-Kuwari')
            ->assertSee('Salma Social Agent')
            ->assertDontSee('Maya Al-Mansoor'); // Editor must NOT appear in Coordinator dropdown!

        // Admin selects the second agent -> coordinator_name and specialist_id bind directly from that agent record
        $this->actingAs($this->admin)
            ->post(route('kpi.social-media.influencers.store'), [
                '_redirect' => 'show',
                'month_key' => $month,
                'specialist_id' => $secondAgent->id,
                'branch' => 'wakrah',
                'influencer_name' => 'Salma Doha',
                'handle' => '@salmadoha',
                'platform' => 'tiktok',
                'visit_date' => '2026-11-25',
            ])
            ->assertRedirect();

        $multiCollab = SocialMediaInfluencerCollab::where('influencer_name', 'Salma Doha')->firstOrFail();
        $this->assertSame($secondAgent->id, $multiCollab->specialist_id);
        $this->assertSame('Salma Social Agent', $multiCollab->coordinator_name);

        // 2. Zero active Social Media Agents (even while an active Editor exists!) -> muted placeholder without crashing or showing Editor/Admin
        User::where('role', 'social_media_agent')->update(['is_active' => false]);

        $this->actingAs($this->admin)
            ->get(route('kpi.social-media.influencers.create', ['month' => $month]))
            ->assertOk()
            ->assertSee('No Social Media Agent assigned')
            ->assertDontSee('<select id="f_coordinator"', false);

        $this->actingAs($this->admin)
            ->post(route('kpi.social-media.influencers.store'), [
                '_redirect' => 'show',
                'month_key' => $month,
                'branch' => 'old_airport',
                'influencer_name' => 'Zero Agent Visit',
                'handle' => '@zeroagent',
                'platform' => 'instagram',
                'visit_date' => '2026-11-26',
            ])
            ->assertRedirect();

        $zeroCollab = SocialMediaInfluencerCollab::where('influencer_name', 'Zero Agent Visit')->firstOrFail();
        $this->assertNull($zeroCollab->specialist_id);
        $this->assertNull($zeroCollab->coordinator_name);
    }

    public function test_organic_social_leads_scoped_agent_rbac_auto_kpi5_dedup_disqualify_and_paid_ads_isolation(): void
    {
        $month = '2026-11';
        $todayQatar = '2026-11-20';
        $scoreService = app(SocialMediaKpiScoreService::class);

        // Configure Month 2+ Target Mode (target = 10 qualified queries -> each qualified unique phone = 4.5 / 45 pts)
        SocialMediaKpiSetting::create([
            'month_key' => $month,
            'user_id' => null,
            'min_offer_stories_per_day' => 2,
            'inbound_queries_target' => 10,
            'influencers_per_branch_target' => 2,
            'is_baseline_month' => false,
            'employment_stage' => SocialMediaKpiSetting::STAGE_CONFIRMED,
            'updated_by' => $this->admin->id,
        ]);

        // Create a WhatsApp / Chat Agent
        $chatAgent = User::factory()->create([
            'name' => 'Areeba WhatsApp Agent',
            'email' => 'areeba.wa@laleen.qa',
            'role' => 'agent',
            'permissions' => User::defaultPermissionsForRole('agent'),
            'is_active' => true,
        ]);

        // Seed an unrelated Paid Meta Ads lead & AdLeadEntry to verify strict isolation
        $paidAdEntry = AdLeadEntry::create([
            'date' => $todayQatar,
            'customer_name' => 'Paid Meta Prospect',
            'phone' => '+97466611122',
            'category' => 'Hair Treatment',
            'branch' => null,
            'status' => 'new',
        ]);
        $paidLead = Lead::create([
            'phone' => '66611122',
            'ad_lead_id' => $paidAdEntry->id,
            'source' => 'Paid Ads · Hair Treatment',
            'category' => 'inquiry',
            'service_interest' => ['Keratin'],
            'next_followup_date' => $todayQatar,
            'customer_remarks' => 'Paid Meta lead - must stay invisible to social agent',
        ]);

        // 0. Standard `+ Add Lead` Modal Restoration & Separate `+ Add Social Lead` / `Social Leads` Tab for Admin & WhatsApp Agents:
        $adminLeadsResp = $this->actingAs($this->admin)->get(route('leads.index'))->assertOk();
        $adminLeadsResp
            ->assertSee('id="openAddSocialLeadBtn"', false)
            ->assertSee('id="openAddAdLeadShortcutBtn"', false)
            ->assertSee('data-bs-target="#addLeadModal"', false)
            ->assertSee('id="addSocialLeadModal"', false)
            ->assertSee('id="addLeadModal"', false)
            ->assertSee('id="socialLeadsPill"', false)
            ->assertSee('Social Leads');

        // Verify `#addLeadSource` inside the restored `+ Add Lead` modal contains ONLY WhatsApp, Walk-in, Referral (NO organic options)
        // AND verify `+ Add Lead` & `+ Add Ad Lead` still render `Category` and `Branch` untouched
        $adminHtml = $adminLeadsResp->getContent();
        $this->assertMatchesRegularExpression('/<select[^>]*id="addLeadSource"[^>]*>(.*?)<\/select>/s', $adminHtml);
        preg_match('/<select[^>]*id="addLeadSource"[^>]*>(.*?)<\/select>/s', $adminHtml, $sourceSelectMatch);
        $sourceSelectHtml = $sourceSelectMatch[1] ?? '';
        $this->assertStringContainsString('WhatsApp', $sourceSelectHtml);
        $this->assertStringContainsString('Walk-in', $sourceSelectHtml);
        $this->assertStringContainsString('Referral', $sourceSelectHtml);
        $this->assertStringNotContainsString('organic_instagram', $sourceSelectHtml);
        $this->assertStringNotContainsString('organic_tiktok', $sourceSelectHtml);
        $this->assertStringNotContainsString('organic_facebook', $sourceSelectHtml);
        $this->assertStringNotContainsString('Organic Instagram', $sourceSelectHtml);

        // Verify `#addLeadModal` still renders Category and Branch inputs
        $this->assertMatchesRegularExpression('/id="addLeadModal".*?<!-- Add Social Lead Modal/s', $adminHtml);
        preg_match('/id="addLeadModal".*?<!-- Add Social Lead Modal/s', $adminHtml, $addLeadModalMatch);
        $addLeadModalHtml = $addLeadModalMatch[0] ?? '';
        $this->assertStringContainsString('name="category"', $addLeadModalHtml);
        $this->assertStringContainsString('name="branch"', $addLeadModalHtml);

        // Verify `#addSocialLeadModal` renders ONLY Phone, Name/Handle, Platform (3 organic options), and Notes — NO Category or Branch!
        $this->assertMatchesRegularExpression('/id="addSocialLeadModal".*?<\/form>/s', $adminHtml);
        preg_match('/id="addSocialLeadModal".*?<\/form>/s', $adminHtml, $socialModalMatch);
        $socialModalHtml = $socialModalMatch[0] ?? '';
        $this->assertStringContainsString('WhatsApp Phone', $socialModalHtml);
        $this->assertStringContainsString('Customer Name / Social Handle', $socialModalHtml);
        $this->assertStringContainsString('Organic Instagram', $socialModalHtml);
        $this->assertStringContainsString('Organic TikTok', $socialModalHtml);
        $this->assertStringContainsString('Organic Facebook', $socialModalHtml);
        $this->assertStringContainsString('DM / Service Notes', $socialModalHtml);
        $this->assertStringNotContainsString('name="category"', $socialModalHtml);
        $this->assertStringNotContainsString('name="branch"', $socialModalHtml);
        $this->assertStringNotContainsString('addSocialLeadCategory', $socialModalHtml);
        $this->assertStringNotContainsString('addSocialLeadBranch', $socialModalHtml);

        // Verify `#adLeadEntryModal` still renders Category and Branch untouched
        $this->assertMatchesRegularExpression('/id="adLeadEntryModal".*?<\/form>/s', $adminHtml);
        preg_match('/id="adLeadEntryModal".*?<\/form>/s', $adminHtml, $adModalMatch);
        $adModalHtml = $adModalMatch[0] ?? '';
        $this->assertStringContainsString('name="category"', $adModalHtml);
        $this->assertStringContainsString('Branch', $adModalHtml);

        // Standard `POST /leads` rejects organic sources server-side (must use dedicated `POST /leads/social`)
        $this->actingAs($chatAgent)
            ->post(route('leads.store'), [
                'customer_name' => 'Wrong Route Organic',
                'country_code' => '974',
                'phone_number' => '55544433',
                'category' => 'inquiry',
                'source' => 'organic_instagram',
                'service_interest' => ['HydraFacial'],
                'next_followup_date' => $todayQatar,
            ])
            ->assertSessionHasErrors('source');

        // Standard `POST /leads` still creates regular WhatsApp leads identically as before
        $this->actingAs($chatAgent)
            ->post(route('leads.store'), [
                'customer_name' => 'Regular WA Prospect',
                'country_code' => '974',
                'phone_number' => '55500011',
                'category' => 'inquiry',
                'source' => 'WhatsApp',
                'branch' => 'old_airport',
                'service_interest' => ['HydraFacial'],
                'next_followup_date' => $todayQatar,
            ])
            ->assertRedirect();

        $regularWaLead = Lead::where('phone', '+97455500011')->where('source', 'WhatsApp')->firstOrFail();

        // 0b. Social Media Editor is strictly blocked (`403`) from CRM Leads & Social Leads!
        $this->actingAs($this->specialist)->get(route('leads.index'))->assertForbidden();
        $this->actingAs($this->specialist)->post(route('leads.social.store'), [
            'customer_name' => 'Editor Blocked Lead',
            'country_code' => '974',
            'phone_number' => '55577788',
            'source' => 'organic_instagram',
        ])->assertForbidden();

        // 1. Scoped Social Media Agent Access in CRM Leads:
        //    - Agent sees ONLY Social Leads + `+ Add Social Lead` (`#addSocialLeadModal`), NEVER sees `#addLeadModal`, `+ Add Ad Lead`, Analytics, Follow-ups bell, Morning Money Brief, Paid Ads lead, or regular WhatsApp lead
        $this->actingAs($this->socialAgent)
            ->get(route('leads.index'))
            ->assertOk()
            ->assertSee('Social Leads')
            ->assertSee('Add Social Lead')
            ->assertSee('id="openAddSocialLeadBtn"', false)
            ->assertSee('id="addSocialLeadModal"', false)
            ->assertSee(route('leads.index'), false)
            ->assertDontSee('id="addLeadModal"', false)
            ->assertDontSee('id="openAddAdLeadShortcutBtn"', false)
            ->assertDontSee('id="adLeadEntryModal"', false)
            ->assertDontSee('id="pendingFollowupsBellBtn"', false)
            ->assertDontSee('id="morningMoneyBriefBanner"', false)
            ->assertDontSee(route('leads.analytics'), false)
            ->assertDontSee('66611122')
            ->assertDontSee('55500011')
            ->assertDontSee('Paid Meta lead - must stay invisible to social agent');

        //    - Agent gets 403 trying to access Paid Ads lead by direct URL/ID, analytics, edit, status change, delete, or standard `leads.store`
        $this->actingAs($this->socialAgent)->get(route('leads.show', $paidLead))->assertForbidden();
        $this->actingAs($this->socialAgent)->get(route('leads.analytics'))->assertForbidden();
        $this->actingAs($this->socialAgent)->get(route('leads.edit', $paidLead))->assertForbidden();
        $this->actingAs($this->socialAgent)->put(route('leads.update', $paidLead), ['customer_name' => 'Hack'])->assertForbidden();
        $this->actingAs($this->socialAgent)->patchJson(route('leads.needful-done', $paidLead), ['needful_done' => 'yes'])->assertForbidden();
        $this->actingAs($this->socialAgent)->delete(route('leads.destroy', $paidLead))->assertForbidden();

        //    - Agent gets 403 on standard `leads.store`, and 403 trying to tamper with source or status on `leads.social.store`
        $this->actingAs($this->socialAgent)
            ->post(route('leads.store'), [
                'customer_name' => 'Blocked Standard Store',
                'country_code' => '974',
                'phone_number' => '55510000',
                'category' => 'inquiry',
                'source' => 'WhatsApp',
                'service_interest' => ['HydraFacial'],
                'next_followup_date' => $todayQatar,
            ])
            ->assertForbidden();

        $this->actingAs($this->socialAgent)
            ->post(route('leads.social.store'), [
                'customer_name' => 'Tamper Source',
                'country_code' => '974',
                'phone_number' => '55510001',
                'source' => 'Meta Ads',
            ])
            ->assertForbidden();

        $this->actingAs($this->socialAgent)
            ->post(route('leads.social.store'), [
                'customer_name' => 'Tamper Status',
                'country_code' => '974',
                'phone_number' => '55510002',
                'source' => 'organic_instagram',
                'needful_done' => 'yes',
            ])
            ->assertForbidden();

        //    - Agent logs a valid `organic_instagram` DM handoff via dedicated `POST leads.social.store` with ONLY phone, name, platform, and notes (NO category or branch!) -> succeeds cleanly with Pending status and null category/branch
        $this->actingAs($this->socialAgent)
            ->post(route('leads.social.store'), [
                'customer_name' => 'Noor (@noor.qa)',
                'country_code' => '974',
                'phone_number' => '55512345',
                'source' => 'organic_instagram',
                'customer_remarks' => 'Asked for weekend slot via IG DM',
            ])
            ->assertRedirect(route('leads.index', ['tab' => 'social_leads']));

        $organicIgLead = Lead::where('phone', '+97455512345')->where('source', 'organic_instagram')->firstOrFail();
        $this->assertSame($todayQatar, $organicIgLead->next_followup_date->toDateString());
        $this->assertNull($organicIgLead->needful_done);
        $this->assertNull($organicIgLead->category);
        $this->assertNull($organicIgLead->categories);
        $this->assertNull($organicIgLead->branch);
        $this->assertSame(Lead::INBOUND_QUAL_PENDING, $organicIgLead->inbound_qualification_status);
        $this->assertSame($this->socialAgent->id, $organicIgLead->logged_by_user_id);
        $this->assertFalse($organicIgLead->isPaidAdLead());
        $this->assertFalse($organicIgLead->isFromAds());

        // Agent STILL gets 403 trying to change status, edit, or delete her own organic lead after logging
        $this->actingAs($this->socialAgent)->get(route('leads.edit', $organicIgLead))->assertForbidden();
        $this->actingAs($this->socialAgent)->put(route('leads.update', $organicIgLead), ['customer_name' => 'Edit Fail'])->assertForbidden();
        $this->actingAs($this->socialAgent)->patchJson(route('leads.needful-done', $organicIgLead), ['needful_done' => 'yes'])->assertForbidden();
        $this->actingAs($this->socialAgent)->delete(route('leads.destroy', $organicIgLead))->assertForbidden();

        // Agent sees her organic lead in Social Leads view (with `Organic IG`, `Pending`, and `Pending WA`, without Paid Ads or regular WhatsApp lead!)
        $this->actingAs($this->socialAgent)
            ->get(route('leads.index'))
            ->assertOk()
            ->assertSee('55512345')
            ->assertSee('Noor (@noor.qa)')
            ->assertSee('Organic IG')
            ->assertSee('Pending WA')
            ->assertDontSee('66611122')
            ->assertDontSee('55500011');

        // Admin & Chat Agent see ONLY organic social leads inside the dedicated `Social Leads` filter tab (`?tab=social_leads`),
        // AND the Social Lead inline status dropdown & Edit modal render ONLY 2 options (`Pending` & `Contacted`)!
        $socialTabResp = $this->actingAs($chatAgent)
            ->get(route('leads.index', ['tab' => 'social_leads']))
            ->assertOk()
            ->assertViewHas('activeTab', 'social_leads')
            ->assertViewHas('leads', function ($leads) use ($organicIgLead, $paidLead) {
                $ids = $leads->pluck('id')->all();

                return in_array($organicIgLead->id, $ids, true)
                    && !in_array($paidLead->id, $ids, true)
                    && $leads->every(fn (Lead $l) => $l->isOrganicSocialLead());
            });

        $socialTabHtml = $socialTabResp->getContent();
        $this->assertMatchesRegularExpression('/<table[^>]*leads-compact-table[^>]*>(.*?)<\/table>/s', $socialTabHtml);
        preg_match('/<table[^>]*leads-compact-table[^>]*>(.*?)<\/table>/s', $socialTabHtml, $socialTableMatch);
        $socialTableHtml = $socialTableMatch[1] ?? '';
        $this->assertStringContainsString('55512345', $socialTableHtml);
        $this->assertStringContainsString('Noor (@noor.qa)', $socialTableHtml);
        $this->assertStringContainsString('Organic IG', $socialTableHtml);
        $this->assertStringContainsString('Pending WA', $socialTableHtml);
        $this->assertStringNotContainsString('66611122', $socialTableHtml);
        $this->assertStringNotContainsString('55500011', $socialTableHtml);

        // Extract inline status dropdown for the Social Lead -> STRICTLY ONLY 2 options: `Pending` and `Contacted`
        $socialInlineSelectPattern = '/<select[^>]*data-lead-id="' . $organicIgLead->id . '"[^>]*>(.*?)<\/select>/s';
        $this->assertMatchesRegularExpression($socialInlineSelectPattern, $socialTableHtml);
        preg_match($socialInlineSelectPattern, $socialTableHtml, $socialSelectMatch);
        $socialSelectHtml = $socialSelectMatch[1] ?? '';
        $this->assertSame(2, preg_match_all('/<option\b/i', $socialSelectHtml));
        $this->assertStringContainsString('>Pending<', $socialSelectHtml);
        $this->assertStringContainsString('value="yes"', $socialSelectHtml);
        $this->assertStringContainsString('>Contacted<', $socialSelectHtml);
        $this->assertStringNotContainsString('value="no"', $socialSelectHtml);
        $this->assertStringNotContainsString('value="disqualified"', $socialSelectHtml);
        $this->assertStringNotContainsString('Not Interested', $socialSelectHtml);
        $this->assertStringNotContainsString('Disqualified', $socialSelectHtml);

        // Extract Edit modal status dropdown for the Social Lead -> STRICTLY ONLY 2 options: `Pending` and `Contacted`
        $socialEditSelectPattern = '/<select[^>]*id="editSocialLeadStatus-' . $organicIgLead->id . '"[^>]*>(.*?)<\/select>/s';
        $this->assertMatchesRegularExpression($socialEditSelectPattern, $socialTabHtml);
        preg_match($socialEditSelectPattern, $socialTabHtml, $socialEditSelectMatch);
        $socialEditSelectHtml = $socialEditSelectMatch[1] ?? '';
        $this->assertSame(2, preg_match_all('/<option\b/i', $socialEditSelectHtml));
        $this->assertStringContainsString('>Pending<', $socialEditSelectHtml);
        $this->assertStringContainsString('>Contacted<', $socialEditSelectHtml);
        $this->assertStringNotContainsString('value="no"', $socialEditSelectHtml);
        $this->assertStringNotContainsString('value="disqualified"', $socialEditSelectHtml);

        // Verify regular lead (`WhatsApp`) and Paid Ad lead STILL render ALL original status options in `Due Today` untouched!
        $dueTodayResp = $this->actingAs($chatAgent)
            ->get(route('leads.index', ['tab' => 'due_today']))
            ->assertOk()
            ->assertSee('55512345')
            ->assertSee('Organic IG');
        $dueTodayHtml = $dueTodayResp->getContent();

        foreach ([$regularWaLead, $paidLead] as $nonSocialLead) {
            $nonSocialSelectPattern = '/<select[^>]*data-lead-id="' . $nonSocialLead->id . '"[^>]*>(.*?)<\/select>/s';
            $this->assertMatchesRegularExpression($nonSocialSelectPattern, $dueTodayHtml);
            preg_match($nonSocialSelectPattern, $dueTodayHtml, $nsMatch);
            $nsSelectHtml = $nsMatch[1] ?? '';
            $this->assertSame(4, preg_match_all('/<option\b/i', $nsSelectHtml));
            $this->assertStringContainsString('— Pending', $nsSelectHtml);
            $this->assertStringContainsString('value="yes"', $nsSelectHtml);
            $this->assertStringContainsString('value="no"', $nsSelectHtml);
            $this->assertStringContainsString('value="disqualified"', $nsSelectHtml);
        }

        // 2. Social Lead Status Validation Isolation (422 on disallowed statuses) & Automatic Inbound Queries Sync:
        foreach (['no', 'disqualified', 'booked'] as $disallowedStatus) {
            $this->actingAs($chatAgent)
                ->patchJson(route('leads.needful-done', $organicIgLead), [
                    'needful_done' => $disallowedStatus,
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('needful_done');
        }
        $this->actingAs($chatAgent)
            ->putJson(route('leads.update', $organicIgLead), [
                'customer_name' => 'Noor (@noor.qa)',
                'country_code' => '974',
                'phone_number' => '55512345',
                'next_followup_date' => $todayQatar,
                'needful_done' => 'no',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('needful_done');

        $organicIgLead->refresh();
        $this->assertNull($organicIgLead->needful_done);
        $this->assertSame(Lead::INBOUND_QUAL_PENDING, $organicIgLead->inbound_qualification_status);

        // Regular WhatsApp leads STILL allow `no` (with lost_reason) and `disqualified` transitions cleanly (zero impact!)
        $this->actingAs($chatAgent)
            ->patchJson(route('leads.needful-done', $regularWaLead), ['needful_done' => 'no', 'lost_reason' => 'Not interested'])
            ->assertOk();
        $this->actingAs($chatAgent)
            ->patchJson(route('leads.needful-done', $regularWaLead), ['needful_done' => 'disqualified'])
            ->assertOk();
        $this->assertSame('disqualified', $regularWaLead->fresh()->needful_done);

        // While `pending`, Agent's Inbound Queries count is STILL 0 (pending_count = 1)
        $beforeContact = $scoreService->buildAgentScorecard($month, $this->socialAgent)['pillars']['inbound_queries'];
        $this->assertSame(0, $beforeContact['total_qualified']);
        $this->assertSame(1, $beforeContact['pending_count']);
        $this->assertEquals(0.0, $beforeContact['points']);

        // WhatsApp / Chat Agent marks the Social Lead as `Contacted` (`needful_done = 'yes'`) -> auto-flips to `qualified` & increments Agent's 45% KPI!
        $this->actingAs($chatAgent)
            ->patchJson(route('leads.needful-done', $organicIgLead), [
                'needful_done' => 'yes',
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'inbound_qualification_status' => Lead::INBOUND_QUAL_QUALIFIED,
            ]);

        $organicIgLead->refresh();
        $this->assertSame('yes', $organicIgLead->needful_done);
        $this->assertSame(Lead::INBOUND_QUAL_QUALIFIED, $organicIgLead->inbound_qualification_status);

        // Toggling back to `Pending` (`''`) cleanly flips back to `pending` (and back to `Contacted` re-qualifies)
        $this->actingAs($chatAgent)
            ->patchJson(route('leads.needful-done', $organicIgLead), ['needful_done' => ''])
            ->assertOk()
            ->assertJson(['success' => true, 'inbound_qualification_status' => Lead::INBOUND_QUAL_PENDING]);
        $this->assertSame(0, $scoreService->buildAgentScorecard($month, $this->socialAgent)['pillars']['inbound_queries']['total_qualified']);

        $this->actingAs($chatAgent)
            ->patchJson(route('leads.needful-done', $organicIgLead), ['needful_done' => 'yes'])
            ->assertOk()
            ->assertJson(['success' => true, 'inbound_qualification_status' => Lead::INBOUND_QUAL_QUALIFIED]);

        // `Social Leads` tab now shows `Qualified` pill for this lead
        $this->actingAs($chatAgent)
            ->get(route('leads.index', ['tab' => 'social_leads']))
            ->assertOk()
            ->assertSee('Qualified');

        $afterContact = $scoreService->buildAgentScorecard($month, $this->socialAgent)['pillars']['inbound_queries'];
        $this->assertSame(1, $afterContact['total_qualified']);
        $this->assertSame(0, $afterContact['pending_count']);
        $this->assertSame(1, $afterContact['platforms']['instagram']['total']);
        $this->assertEquals(10.0, $afterContact['pct']);
        $this->assertEquals(4.5, $afterContact['points']); // 1/10 * 45 = 4.5 pts

        // Chat Agent can also log an Organic TikTok Social Lead via `+ Add Social Lead` (`leads.social.store`)
        $this->actingAs($chatAgent)
            ->post(route('leads.social.store'), [
                'customer_name' => 'Sara Bio Click',
                'country_code' => '974',
                'phone_number' => '55567890',
                'source' => 'organic_tiktok',
                'customer_remarks' => 'Direct WhatsApp from TikTok bio link',
            ])
            ->assertRedirect(route('leads.index', ['tab' => 'social_leads']));

        $directTikTokLead = Lead::where('phone', '+97455567890')->where('source', 'organic_tiktok')->firstOrFail();
        $this->assertNull($directTikTokLead->category);
        $this->assertNull($directTikTokLead->branch);
        $this->assertSame(Lead::INBOUND_QUAL_PENDING, $directTikTokLead->inbound_qualification_status);

        // Simulate Calendar booking on TikTok lead -> auto-qualifies & counted in Booked From Organic
        $directTikTokLead->update(['needful_done' => 'booked', 'next_followup_date' => null]);
        $directTikTokLead->refresh();
        $this->assertSame(Lead::INBOUND_QUAL_QUALIFIED, $directTikTokLead->inbound_qualification_status);

        // 3. Anti-Gaming +974 Monthly Deduplication & Pending Exclusion:
        $this->actingAs($this->socialAgent)
            ->post(route('leads.social.store'), [
                'customer_name' => 'Noor Repeat DM',
                'country_code' => '974',
                'phone_number' => '+974 55512345',
                'source' => 'organic_instagram',
                'customer_remarks' => 'Repeat inquiry on Gel Polish',
            ])
            ->assertRedirect(route('leads.index', ['tab' => 'social_leads']));

        $duplicateLead = Lead::where('phone', '+97455512345')->where('id', '!=', $organicIgLead->id)->firstOrFail();
        $this->actingAs($chatAgent)
            ->patchJson(route('leads.needful-done', $duplicateLead), ['needful_done' => 'yes'])
            ->assertOk();

        // An uncontacted (`Pending`) Facebook Social Lead does NOT count toward KPI!
        $this->actingAs($this->socialAgent)
            ->post(route('leads.social.store'), [
                'customer_name' => 'Lina Pending FB',
                'country_code' => '974',
                'phone_number' => '55599999',
                'source' => 'organic_facebook',
                'customer_remarks' => 'Awaiting WhatsApp contact',
            ])
            ->assertRedirect(route('leads.index', ['tab' => 'social_leads']));

        $pendingFbLead = Lead::where('phone', '+97455599999')->where('source', 'organic_facebook')->firstOrFail();
        $this->assertNull($pendingFbLead->needful_done);
        $this->assertSame(Lead::INBOUND_QUAL_PENDING, $pendingFbLead->inbound_qualification_status);

        // Verify Inbound Queries totals: ONLY 2 unique qualified phones (`55512345` counted ONCE + `55567890`), 0 FB qualified, 1 Booked (50%), 1 Pending, 1 Duplicate!
        $finalInbound = $scoreService->buildAgentScorecard($month, $this->socialAgent)['pillars']['inbound_queries'];
        $this->assertSame(2, $finalInbound['total_qualified']);
        $this->assertSame(1, $finalInbound['platforms']['instagram']['total']);
        $this->assertSame(1, $finalInbound['platforms']['tiktok']['total']);
        $this->assertSame(0, $finalInbound['platforms']['facebook']['total']);
        $this->assertSame(1, $finalInbound['booked_count']);
        $this->assertEquals(50.0, $finalInbound['booked_conversion_pct']);
        $this->assertSame(1, $finalInbound['pending_count']);
        $this->assertSame(1, $finalInbound['duplicate_count']);
        $this->assertEquals(9.0, $finalInbound['points']); // 2/10 * 45 = 9.0 pts

        // 4. Paid Ads Isolation: Organic leads NEVER create AdLeadEntry rows or alter Ads Conversion Report totals
        $this->assertSame(1, AdLeadEntry::count());
        $adsReport = new KpiAdsConversionReport([
            'date_from' => Carbon::parse('2026-11-01'),
            'date_to' => Carbon::parse('2026-11-30'),
        ]);
        $adsTotals = $adsReport->totals();
        $this->assertSame(1, (int) $adsTotals['total_leads']);
        $this->assertSame(0, (int) $adsTotals['total_bookings']);

        // 5. Read-Only Automated Page: `/marketing/content/inbound-queries` renders live synced leads, Duplicate pill, Open Social Leads CTA for Admin & Agent (hidden for Editor!)
        $this->actingAs($this->admin)
            ->get('/marketing/content/inbound-queries?month=' . $month)
            ->assertOk()
            ->assertSee('Qualified Inbound Queries')
            ->assertSee('Qualified Queries')
            ->assertSee('Booked From Organic')
            ->assertSee('50.0% conversion')
            ->assertSee('Platform Split')
            ->assertSee('auto-synced from CRM Leads')
            ->assertSee('Open Social Leads')
            ->assertSee('Noor (@noor.qa)')
            ->assertSee('Sara Bio Click')
            ->assertSee('Lina Pending FB')
            ->assertSee('Duplicate')
            ->assertDontSee('Log Queries')
            ->assertDontSee('id="logInboundQueryModal"', false);

        $this->actingAs($this->socialAgent)
            ->get('/marketing/content/inbound-queries?month=' . $month)
            ->assertOk()
            ->assertSee('Open Social Leads');

        $this->actingAs($this->specialist)
            ->get('/marketing/content/inbound-queries?month=' . $month)
            ->assertOk()
            ->assertDontSee('Open Social Leads');
    }

    /**
     * Fast helper to seed unique qualified Organic Social CRM Lead rows for Agent's Inbound Queries scoring tests.
     */
    private function seedQualifiedOrganicLeads(string $monthKey, int $igCount, int $ttCount, int $fbCount, int $phoneStart = 50000001): void
    {
        $ts = Carbon::createFromFormat('Y-m-d', $monthKey . '-12', 'Asia/Qatar')->setTime(12, 0, 0)->utc()->toDateTimeString();
        $rows = [];
        $phoneCursor = $phoneStart;

        $plan = [
            'organic_instagram' => $igCount,
            'organic_tiktok' => $ttCount,
            'organic_facebook' => $fbCount,
        ];

        foreach ($plan as $source => $count) {
            for ($i = 0; $i < $count; $i++) {
                $rows[] = [
                    'phone' => (string) $phoneCursor++,
                    'logged_by_user_id' => $this->socialAgent->id,
                    'category' => 'inquiry',
                    'categories' => json_encode(['inquiry']),
                    'source' => $source,
                    'inbound_qualification_status' => Lead::INBOUND_QUAL_QUALIFIED,
                    'branch' => 'old_airport',
                    'service_interest' => json_encode(['Offer Inquiry / General Inquiry']),
                    'needful_done' => 'yes',
                    'created_at' => $ts,
                    'updated_at' => $ts,
                ];
            }
        }

        if ($rows !== []) {
            DB::table('leads')->insert($rows);
        }
    }
}
