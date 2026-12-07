<?php

namespace Tests\Feature;

use App\Models\SocialContentPlan;
use App\Models\SocialDailyStoryLog;
use App\Models\SocialMediaDriveAudit;
use App\Models\SocialMediaGraphicRequest;
use App\Models\SocialMediaKpiSetting;
use App\Models\Staff;
use App\Models\User;
use App\Support\SocialMediaKpiScoreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ContentCalendarEditorTargetsUpgradeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $opsLead;
    private User $editor;
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2026, 11, 20, 14, 0, 0, 'Asia/Qatar'));

        $this->admin = User::factory()->create([
            'name' => 'Afnan Admin',
            'email' => 'admin.wcc.upgrade@laleen.qa',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->opsLead = User::factory()->create([
            'name' => 'Arbab Ops Lead',
            'email' => 'ops.wcc.upgrade@laleen.qa',
            'role' => 'ops_lead',
            'permissions' => User::defaultPermissionsForRole('ops_lead'),
            'is_active' => true,
        ]);

        $this->editor = User::factory()->create([
            'name' => 'Maya Editor',
            'email' => 'maya.wcc.upgrade@laleen.qa',
            'role' => 'social_media_editor',
            'permissions' => User::defaultPermissionsForRole('social_media_editor'),
            'is_active' => true,
        ]);
        Staff::create([
            'name' => 'Maya Editor',
            'branch' => null,
            'is_remote' => true,
            'bookable' => false,
            'user_id' => $this->editor->id,
        ]);

        $this->agent = User::factory()->create([
            'name' => 'Laila Agent',
            'email' => 'laila.wcc.upgrade@laleen.qa',
            'role' => 'social_media_agent',
            'permissions' => User::defaultPermissionsForRole('social_media_agent'),
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_adding_second_video_slot_on_same_day_platform_toggles_and_monthly_video_progress(): void
    {
        // Load week 2026-11-16 (Mon Nov 16 .. Sun Nov 22)
        $this->actingAs($this->editor)
            ->get(route('kpi.content-calendar.index', ['week' => '2026-11-16']))
            ->assertOk()
            ->assertSee('0</strong> / <span id="wccMonthlyVideosTarget">25</span> this month', false);

        // Add a 2nd video slot on Monday 2026-11-16
        $addResp = $this->actingAs($this->editor)
            ->postJson(route('kpi.content-calendar.add-item'), [
                'week_start_date' => '2026-11-16',
                'day_of_week' => 'Monday',
                'specialist_id' => $this->editor->id,
                'month_key' => '2026-11',
            ]);

        $addResp->assertCreated()
            ->assertJsonPath('plan.day_of_week', 'Monday')
            ->assertJsonPath('plan.sort_order', 1)
            ->assertJsonPath('plan.content_type', 'video')
            ->assertJsonPath('plan.platforms', ['instagram', 'tiktok', 'facebook']);

        $mondaySlots = SocialContentPlan::where('week_start_date', '2026-11-16')
            ->where('day_of_week', 'Monday')
            ->orderBy('sort_order')
            ->get();
        $this->assertCount(2, $mondaySlots);

        // Mark both Monday videos posted (within scheduled date on Nov 16) with distinct platform sets
        Carbon::setTestNow(Carbon::create(2026, 11, 16, 18, 0, 0, 'Asia/Qatar'));

        $this->actingAs($this->editor)
            ->patchJson(route('kpi.content-calendar.inline-update', $mondaySlots[0]), [
                'focus' => 'Hair Gloss Reel #1',
                'format' => 'Reel / Short Video',
                'platforms' => ['instagram', 'tiktok'],
                'proof_url' => 'https://instagram.com/reel/mon_slot_1',
                'month_key' => '2026-11',
            ])
            ->assertOk()
            ->assertJsonPath('plan.status', 'posted')
            ->assertJsonPath('plan.on_time', true)
            ->assertJsonPath('plan.platforms', ['instagram', 'tiktok'])
            ->assertJsonPath('monthly_summary.videos_posted', 1);

        $this->actingAs($this->editor)
            ->patchJson(route('kpi.content-calendar.inline-update', $mondaySlots[1]), [
                'focus' => 'Nails Transformation Reel #2',
                'format' => 'Before / After Reel',
                'platforms' => ['instagram', 'tiktok', 'facebook'],
                'proof_url' => 'https://tiktok.com/@laleen/video/mon_slot_2',
                'month_key' => '2026-11',
            ])
            ->assertOk()
            ->assertJsonPath('plan.status', 'posted')
            ->assertJsonPath('plan.on_time', true)
            ->assertJsonPath('monthly_summary.videos_posted', 2);

        // Verify syncLegacyColumns did NOT falsely flip are_stories_posted = true for posted Reels
        $this->assertFalse((bool) $mondaySlots[0]->fresh()->are_stories_posted);
        $this->assertFalse((bool) $mondaySlots[1]->fresh()->are_stories_posted);

        // Verify platformContentBreakdown reads real platforms instead of hardcoding Instagram
        $scorecard = app(SocialMediaKpiScoreService::class)->buildEditorScorecard('2026-11', $this->editor);
        $plats = $scorecard['pillars']['calendar_execution']['platforms'];
        $this->assertSame(2, $plats['instagram']['posted_on_time']);
        $this->assertSame(2, $plats['tiktok']['posted_on_time']);
        $this->assertSame(1, $plats['facebook']['posted_on_time']);

        // Extra slot can be removed, while base slot cannot be deleted when it's the last remaining slot for that day
        $this->actingAs($this->editor)
            ->deleteJson(route('kpi.content-calendar.destroy-item', $mondaySlots[1]))
            ->assertOk()
            ->assertJsonPath('deleted_id', $mondaySlots[1]->id);

        $this->actingAs($this->editor)
            ->deleteJson(route('kpi.content-calendar.destroy-item', $mondaySlots[0]))
            ->assertStatus(422);
    }

    public function test_daily_four_story_tracker_is_independent_applies_seven_days_per_week_and_caps_at_daily_target(): void
    {
        // Set weekly_off = 'Sunday' to prove stories STILL apply 7 days/week (including Sunday off day)
        SocialMediaKpiSetting::create([
            'month_key' => '2026-10',
            'user_id' => $this->editor->id,
            'monthly_videos_target' => 25,
            'daily_stories_target' => 4,
            'employment_stage' => SocialMediaKpiSetting::STAGE_CONFIRMED,
            'weekly_off' => 'Sunday',
            'updated_by' => $this->admin->id,
        ]);

        // Log 4 stories on Sunday 2026-10-04 via endpoint (independently of Reels)
        $this->actingAs($this->editor)
            ->patchJson(route('kpi.content-calendar.daily-stories'), [
                'date' => '2026-10-04',
                'stories_count' => 4,
                'month_key' => '2026-10',
            ])
            ->assertOk()
            ->assertJsonPath('stories_count', 4)
            ->assertJsonPath('daily_target', 4)
            ->assertJsonPath('completed', true);

        // Bulk-log 8 stories on Monday 2026-10-05 — must be capped at 4 credited stories!
        $this->actingAs($this->editor)
            ->patchJson(route('kpi.content-calendar.daily-stories'), [
                'date' => '2026-10-05',
                'stories_count' => 8,
                'month_key' => '2026-10',
            ])
            ->assertOk()
            ->assertJsonPath('stories_count', 8);

        // October has 31 days -> expectedStories = 31 * 4 = 124 (all 7 days/week, weekly_off NOT excluded)
        // Capped credited total = min(4,4) + min(4,8) = 8 (NOT 12!)
        $scorecard = app(SocialMediaKpiScoreService::class)->buildEditorScorecard('2026-10', $this->editor);
        $pCal = $scorecard['pillars']['calendar_execution'];

        $this->assertSame(12, $pCal['stories_raw_total']);
        $this->assertSame(8, $pCal['stories_capped_total']);
        $this->assertSame(124, $pCal['stories_expected_mtd']);
        $this->assertEquals(round((8 / 124) * 15.0, 2), $pCal['stories_points']);
        $this->assertSame(0, SocialContentPlan::count()); // Proves completely decoupled from Reels
    }

    public function test_on_time_vs_late_detection_in_qatar_timezone_lowers_on_time_subscore_while_crediting_video_volume(): void
    {
        // Past full month October 2026 (31 days)
        // Video 1 scheduled Oct 10, posted Oct 10 23:30 Asia/Qatar => ON TIME
        $video1 = SocialContentPlan::create([
            'week_start_date' => '2026-10-05',
            'date' => '2026-10-10',
            'day_of_week' => 'Saturday',
            'sort_order' => 0,
            'assigned_user_id' => $this->editor->id,
            'focus' => 'On-Time Video',
            'format' => 'Reel / Short Video',
            'status' => 'pending',
        ]);

        Carbon::setTestNow(Carbon::create(2026, 10, 10, 23, 30, 0, 'Asia/Qatar'));
        $this->actingAs($this->editor)
            ->patchJson(route('kpi.content-calendar.inline-update', $video1), [
                'proof_url' => 'https://instagram.com/reel/oct10_ontime',
            ])
            ->assertOk()
            ->assertJsonPath('plan.status', 'posted')
            ->assertJsonPath('plan.on_time', true);

        // Video 2 scheduled Oct 11, posted Oct 12 00:05 Asia/Qatar => LATE
        $video2 = SocialContentPlan::create([
            'week_start_date' => '2026-10-05',
            'date' => '2026-10-11',
            'day_of_week' => 'Sunday',
            'sort_order' => 0,
            'assigned_user_id' => $this->editor->id,
            'focus' => 'Late Video',
            'format' => 'Before / After Reel',
            'status' => 'pending',
        ]);

        Carbon::setTestNow(Carbon::create(2026, 10, 12, 0, 5, 0, 'Asia/Qatar'));
        $this->actingAs($this->editor)
            ->patchJson(route('kpi.content-calendar.inline-update', $video2), [
                'proof_url' => 'https://instagram.com/reel/oct11_late',
            ])
            ->assertOk()
            ->assertJsonPath('plan.status', 'posted')
            ->assertJsonPath('plan.on_time', false);

        // Return clock to Nov 20 so October is evaluated as a full past month
        Carbon::setTestNow(Carbon::create(2026, 11, 20, 14, 0, 0, 'Asia/Qatar'));
        $pCal = app(SocialMediaKpiScoreService::class)
            ->buildEditorScorecard('2026-10', $this->editor)['pillars']['calendar_execution'];

        // Both videos count toward video volume (2/25 * 25 = 2.0 pts),
        // while On-Time Execution is 1/2 = 50% (2.5 / 5 pts)
        $this->assertSame(2, $pCal['videos_posted']);
        $this->assertEquals(2.0, $pCal['videos_points']);
        $this->assertSame(2, $pCal['planned_count']);
        $this->assertSame(1, $pCal['posted_on_time_count']);
        $this->assertSame(1, $pCal['late_count']);
        $this->assertEquals(50.0, $pCal['on_time_pct']);
        $this->assertEquals(2.5, $pCal['on_time_points']);
        $this->assertEquals(4.5, $pCal['points']);
    }

    public function test_anti_gaming_check_two_posted_videos_in_full_past_month_scores_seven_not_forty_five(): void
    {
        // Full past month: October 2026 (we are on Nov 20, 2026)
        foreach ([['2026-10-05', 'Monday', '2026-10-05'], ['2026-10-05', 'Tuesday', '2026-10-06']] as $idx => [$wk, $day, $dt]) {
            SocialContentPlan::create([
                'week_start_date' => $wk,
                'date' => $dt,
                'day_of_week' => $day,
                'sort_order' => 0,
                'assigned_user_id' => $this->editor->id,
                'focus' => "Minimal Video {$idx}",
                'format' => 'Reel / Short Video',
                'proof_url' => "https://instagram.com/reel/antigame_{$idx}",
                'status' => 'posted',
                'posted_at' => Carbon::parse("{$dt} 18:00:00", 'Asia/Qatar'),
                'on_time' => true,
            ]);
        }

        $scorecard = app(SocialMediaKpiScoreService::class)->buildEditorScorecard('2026-10', $this->editor);
        $pCal = $scorecard['pillars']['calendar_execution'];

        // Videos: 2/25 * 25 = 2.0 | Stories: 0/124 * 15 = 0.0 | On-Time: 2/2 * 5 = 5.0 => 7.0 / 45.0 pts
        $this->assertTrue($pCal['scored']);
        $this->assertEquals(2.0, $pCal['videos_points']);
        $this->assertEquals(0.0, $pCal['stories_points']);
        $this->assertEquals(5.0, $pCal['on_time_points']);
        $this->assertEquals(7.0, $pCal['points']);
        $this->assertEquals(15.6, $pCal['pct']);
        $this->assertFalse($pCal['passing']);
    }

    public function test_full_target_hit_scores_exact_45_points_and_renders_three_line_breakdown_in_scorecards(): void
    {
        // Full past month: October 2026 (31 days)
        // Seed 25 on-time videos across October + 4 stories on EVERY SINGLE DAY (31 days * 4 = 124)
        for ($day = 1; $day <= 31; $day++) {
            $date = Carbon::create(2026, 10, $day, 12, 0, 0, 'Asia/Qatar');
            $dateStr = $date->toDateString();

            SocialDailyStoryLog::create([
                'date' => $dateStr,
                'user_id' => $this->editor->id,
                'stories_count' => 4,
                'updated_by' => $this->editor->id,
            ]);

            if ($day <= 25) {
                $mondayStr = $date->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
                SocialContentPlan::create([
                    'week_start_date' => $mondayStr,
                    'date' => $dateStr,
                    'day_of_week' => $date->format('l'),
                    'sort_order' => 0,
                    'assigned_user_id' => $this->editor->id,
                    'focus' => "Oct Video {$day}",
                    'format' => 'Reel / Short Video',
                    'platforms' => ['instagram', 'tiktok', 'facebook'],
                    'proof_url' => "https://instagram.com/reel/oct_full_{$day}",
                    'status' => 'posted',
                    'posted_at' => $date->copy()->setTime(19, 0),
                    'on_time' => true,
                ]);
            }
        }

        // Also seed 100% Graphics & 100% Drive Audits so total Editor scorecard = 100.0 / 100
        SocialMediaDriveAudit::create([
            'audit_date' => '2026-10-09',
            'month_key' => '2026-10',
            'specialist_id' => $this->editor->id,
            'passed' => true,
            'unfiled_clips_count' => 0,
            'within_48h_sla' => true,
            'checked_by' => $this->admin->id,
        ]);
        SocialMediaGraphicRequest::create([
            'month_key' => '2026-10',
            'specialist_id' => $this->editor->id,
            'service_name' => 'October Hair Offer Flyer',
            'description' => '1080x1350 promo flyer',
            'platform' => 'instagram',
            'timeframe_hours' => 48,
            'timeframe_label' => '48 Hours',
            'due_at' => Carbon::create(2026, 10, 12, 18, 0, 0, 'Asia/Qatar'),
            'status' => SocialMediaGraphicRequest::STATUS_COMPLETED,
            'completed_at' => Carbon::create(2026, 10, 11, 14, 0, 0, 'Asia/Qatar'),
            'delivered_on_time' => true,
            'error_free' => true,
            'has_revisions' => false,
            'requested_by' => $this->admin->id,
            'completed_by' => $this->editor->id,
        ]);

        $scorecard = app(SocialMediaKpiScoreService::class)->buildEditorScorecard('2026-10', $this->editor);
        $pCal = $scorecard['pillars']['calendar_execution'];

        $this->assertEquals(25.0, $pCal['videos_points']);
        $this->assertEquals(15.0, $pCal['stories_points']);
        $this->assertEquals(5.0, $pCal['on_time_points']);
        $this->assertEquals(45.0, $pCal['points']);
        $this->assertEquals(100.0, $pCal['pct']);
        $this->assertTrue($pCal['passing']);
        $this->assertEquals(100.0, $scorecard['overall_score']);

        // Executive KPI Dashboard (/kpis) renders exact 3-line breakdown
        $hubResp = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => '2026-10']))
            ->assertOk()
            ->assertSee('Videos: 25/25 (25/25 pts)')
            ->assertSee('Daily Stories: 124/124 (15/15 pts)')
            ->assertSee('On-Time Plan: 100% (5/5 pts)');

        // Staff Portal (/my-profile?tab=performance) renders the exact same 3-line breakdown for the Editor
        Carbon::setTestNow(Carbon::create(2026, 10, 31, 20, 0, 0, 'Asia/Qatar'));
        $this->actingAs($this->editor)
            ->get('/my-profile?tab=performance')
            ->assertOk()
            ->assertSee('Videos: 25/25 (25/25 pts)')
            ->assertSee('Daily Stories: 124/124 (15/15 pts)')
            ->assertSee('On-Time Plan: 100% (5/5 pts)');
    }

    public function test_content_hub_card_renders_live_monthly_videos_and_daily_stories_metrics(): void
    {
        // Current month: Nov 20, 2026 -> seed 3 posted videos + 3 stories today
        foreach (['2026-11-16' => 'Monday', '2026-11-17' => 'Tuesday', '2026-11-18' => 'Wednesday'] as $dt => $day) {
            SocialContentPlan::create([
                'week_start_date' => '2026-11-16',
                'date' => $dt,
                'day_of_week' => $day,
                'assigned_user_id' => $this->editor->id,
                'focus' => "Nov Video {$day}",
                'format' => 'Reel / Short Video',
                'proof_url' => "https://instagram.com/reel/nov_{$day}",
                'status' => 'posted',
                'posted_at' => Carbon::parse("{$dt} 18:00:00", 'Asia/Qatar'),
                'on_time' => true,
            ]);
        }
        SocialDailyStoryLog::create([
            'date' => '2026-11-20',
            'user_id' => $this->editor->id,
            'stories_count' => 3,
            'updated_by' => $this->editor->id,
        ]);

        $this->actingAs($this->admin)
            ->get(route('kpi.social-media.index', ['month' => '2026-11', 'specialist' => $this->editor->id]))
            ->assertOk()
            ->assertSee('3 / 25 videos · 3 / 4 stories today')
            ->assertDontSee('posted this week');

        // Past month: October 2026 -> seed 10 videos + 31 days * 2 stories = 62 / 124 = 50% stories
        for ($d = 1; $d <= 31; $d++) {
            $date = Carbon::create(2026, 10, $d, 12, 0, 0, 'Asia/Qatar');
            SocialDailyStoryLog::create([
                'date' => $date->toDateString(),
                'user_id' => $this->editor->id,
                'stories_count' => 2,
                'updated_by' => $this->editor->id,
            ]);
            if ($d <= 10) {
                SocialContentPlan::create([
                    'week_start_date' => $date->copy()->startOfWeek(Carbon::MONDAY)->toDateString(),
                    'date' => $date->toDateString(),
                    'day_of_week' => $date->format('l'),
                    'assigned_user_id' => $this->editor->id,
                    'focus' => "Oct Past Video {$d}",
                    'format' => 'Reel / Short Video',
                    'proof_url' => "https://instagram.com/reel/past_{$d}",
                    'status' => 'posted',
                    'posted_at' => $date,
                    'on_time' => true,
                ]);
            }
        }

        $this->actingAs($this->admin)
            ->get(route('kpi.social-media.index', ['month' => '2026-10', 'specialist' => $this->editor->id]))
            ->assertOk()
            ->assertSee('10 / 25 videos · 50% stories');
    }

    public function test_content_settings_modal_splits_cleanly_from_agent_settings_and_saves_editor_targets(): void
    {
        // Content hub Settings modal shows ONLY Editor targets and hides Offer Stories + Agent fields
        $contentResp = $this->actingAs($this->admin)
            ->get(route('kpi.social-media.index', ['month' => '2026-11', 'specialist' => $this->editor->id]))
            ->assertOk();

        $contentResp->assertSee('Monthly Videos Target')
            ->assertSee('Daily Stories Target')
            ->assertSee('Employment Stage')
            ->assertSee('Working Hours')
            ->assertSee('Weekly Off')
            ->assertDontSee('Min Offer Stories / Day')
            ->assertDontSee('Min Reels / Week')
            ->assertDontSee('Month 1 Baseline Mode')
            ->assertDontSee('Month 2+ Inbound Queries Target')
            ->assertDontSee('Influencers / Branch Target');

        // Social Media Management Settings modal shows Agent fields and hides Editor video/story targets
        $smmResp = $this->actingAs($this->admin)
            ->get(route('marketing.social-media-management.index', ['month' => '2026-11', 'specialist' => $this->agent->id]))
            ->assertOk();

        $smmResp->assertSee('Month 1 Baseline Mode')
            ->assertSee('Month 2+ Inbound Queries Target')
            ->assertSee('Influencers / Branch Target')
            ->assertDontSee('Monthly Videos Target')
            ->assertDontSee('Daily Stories Target')
            ->assertDontSee('Min Offer Stories / Day');

        // Saving Content Settings persists monthly_videos_target & daily_stories_target per-editor without needing min_offer_stories_per_day
        $this->actingAs($this->admin)
            ->post(route('kpi.social-media.settings.save'), [
                'month_key' => '2026-11',
                'settings_scope' => 'content',
                'return_to' => 'content',
                'user_id' => $this->editor->id,
                'return_specialist' => $this->editor->id,
                'monthly_videos_target' => 28,
                'daily_stories_target' => 5,
                'employment_stage' => SocialMediaKpiSetting::STAGE_CONFIRMED,
                'working_hours' => '10:00 AM - 7:00 PM QAT',
                'weekly_off' => 'Friday',
            ])
            ->assertRedirect(route('kpi.social-media.index', ['month' => '2026-11', 'specialist' => $this->editor->id]));

        $this->assertDatabaseHas('social_media_kpi_settings', [
            'month_key' => '2026-11',
            'user_id' => $this->editor->id,
            'monthly_videos_target' => 28,
            'daily_stories_target' => 5,
            'weekly_off' => 'Friday',
        ]);
    }

    public function test_ops_lead_has_editable_content_calendar_ui_and_can_execute_calendar_mutations(): void
    {
        // Confirm default ops_lead preset still has operations=edit & kpis=view
        $this->assertTrue($this->opsLead->canEdit('operations'));
        $this->assertFalse($this->opsLead->canEdit('kpis'));

        // Ops Lead sees editable calendar controls (Upload PDF, + Add Post, editable story/platform pills, NOT readonly)
        $resp = $this->actingAs($this->opsLead)
            ->get(route('kpi.content-calendar.index', ['week' => '2026-11-16']))
            ->assertOk();

        $resp->assertSee('Upload PDF')
            ->assertSee('+ Add Post')
            ->assertSee('const canEditCalendar = true;', false);

        // Ops Lead can add a slot, log daily stories, and inline-update a day row
        $this->actingAs($this->opsLead)
            ->postJson(route('kpi.content-calendar.add-item'), [
                'week_start_date' => '2026-11-16',
                'day_of_week' => 'Wednesday',
            ])
            ->assertCreated();

        $this->actingAs($this->opsLead)
            ->patchJson(route('kpi.content-calendar.daily-stories'), [
                'date' => '2026-11-18',
                'stories_count' => 4,
            ])
            ->assertOk()
            ->assertJsonPath('stories_count', 4);

        // Social Media Agent remains strictly read-only (403 on all new endpoints)
        $this->actingAs($this->agent)
            ->postJson(route('kpi.content-calendar.add-item'), [
                'week_start_date' => '2026-11-16',
                'day_of_week' => 'Wednesday',
            ])
            ->assertForbidden();

        $this->actingAs($this->agent)
            ->patchJson(route('kpi.content-calendar.daily-stories'), [
                'date' => '2026-11-18',
                'stories_count' => 4,
            ])
            ->assertForbidden();
    }

    public function test_no_reel_stories_only_option_excludes_from_on_time_denominator_and_restores_seamlessly(): void
    {
        // Seed week 2026-10-05 inside full past month October 2026
        $this->actingAs($this->editor)
            ->get(route('kpi.content-calendar.index', ['week' => '2026-10-05']))
            ->assertOk();

        $monday = SocialContentPlan::where('week_start_date', '2026-10-05')->where('day_of_week', 'Monday')->firstOrFail();
        $tuesday = SocialContentPlan::where('week_start_date', '2026-10-05')->where('day_of_week', 'Tuesday')->firstOrFail();

        // Monday: real video posted on time
        Carbon::setTestNow(Carbon::create(2026, 10, 5, 18, 0, 0, 'Asia/Qatar'));
        $this->actingAs($this->editor)
            ->patchJson(route('kpi.content-calendar.inline-update', $monday), [
                'focus' => 'Hair Gloss Reel',
                'format' => 'Reel / Short Video',
                'proof_url' => 'https://instagram.com/reel/oct_mon_reel',
                'month_key' => '2026-10',
            ])
            ->assertOk()
            ->assertJsonPath('plan.status', 'posted')
            ->assertJsonPath('plan.on_time', true);

        // Tuesday: set to "No Reel (Stories Only)" — no proof URL needed, excluded from feed-post count (total_days drops 7 -> 6)
        $resStoriesOnly = $this->actingAs($this->editor)
            ->patchJson(route('kpi.content-calendar.inline-update', $tuesday), [
                'format' => SocialContentPlan::FORMAT_STORIES_ONLY,
                'month_key' => '2026-10',
            ]);

        $resStoriesOnly->assertOk()
            ->assertJsonPath('plan.format', 'No Reel (Stories Only)')
            ->assertJsonPath('plan.content_type', 'stories_only')
            ->assertJsonPath('plan.is_stories_only', true)
            ->assertJsonPath('plan.is_reel_skipped', true)
            ->assertJsonPath('weekly_stats.total_days', 6)
            ->assertJsonPath('weekly_stats.stories_only_count', 1)
            ->assertJsonPath('weekly_stats.completed_count', 1);

        // Attempting to toggle Posted on a Stories-Only row cleanly rejects with 422
        $this->actingAs($this->editor)
            ->patchJson(route('kpi.content-calendar.toggle-status', $tuesday), [
                'field' => 'posted',
                'proof_url' => 'https://instagram.com/reel/should_not_post',
            ])
            ->assertStatus(422);

        // Log 4 stories on Tuesday (Stories-Only day) -> MUST still count toward 15-pt Daily Stories KPI
        $this->actingAs($this->editor)
            ->patchJson(route('kpi.content-calendar.daily-stories'), [
                'date' => '2026-10-06',
                'stories_count' => 4,
                'month_key' => '2026-10',
            ])
            ->assertOk();

        // Evaluate October 2026 KPI (from Nov 20, 2026):
        // On-Time Plan Execution must be 1/1 = 100% (5.0/5 pts) because Tuesday's Stories-Only slot is excluded!
        // Daily Stories still counts Tuesday's 4 stories out of 124 expected (31 days * 4).
        Carbon::setTestNow(Carbon::create(2026, 11, 20, 14, 0, 0, 'Asia/Qatar'));
        $pCal = app(SocialMediaKpiScoreService::class)
            ->buildEditorScorecard('2026-10', $this->editor)['pillars']['calendar_execution'];

        $this->assertSame(1, $pCal['planned_count']);
        $this->assertSame(1, $pCal['posted_on_time_count']);
        $this->assertEquals(100.0, $pCal['on_time_pct']);
        $this->assertEquals(5.0, $pCal['on_time_points']);
        $this->assertSame(4, $pCal['stories_capped_total']);
        $this->assertSame(124, $pCal['stories_expected_mtd']);

        // Switching Tuesday back to "Reel / Short Video" restores normal pending video slot seamlessly
        $restoreRes = $this->actingAs($this->editor)
            ->patchJson(route('kpi.content-calendar.inline-update', $tuesday), [
                'format' => 'Reel / Short Video',
                'month_key' => '2026-10',
            ]);

        $restoreRes->assertOk()
            ->assertJsonPath('plan.is_stories_only', false)
            ->assertJsonPath('plan.is_reel_skipped', false)
            ->assertJsonPath('plan.content_type', 'video')
            ->assertJsonPath('plan.status', 'pending')
            ->assertJsonPath('weekly_stats.total_days', 7)
            ->assertJsonPath('weekly_stats.stories_only_count', 0);
    }

    public function test_daily_stories_plan_persists_independently_of_stories_count_for_reel_and_stories_only_days(): void
    {
        $this->actingAs($this->editor)
            ->get(route('kpi.content-calendar.index', ['week' => '2026-11-16']))
            ->assertOk();

        $monday = SocialContentPlan::where('week_start_date', '2026-11-16')->where('day_of_week', 'Monday')->firstOrFail();
        $tuesday = SocialContentPlan::where('week_start_date', '2026-11-16')->where('day_of_week', 'Tuesday')->firstOrFail();

        // Monday is a Reel + Stories day (with an extra 2nd post too)
        $monday->update(['focus' => 'Monday Keratin Reel', 'format' => 'Reel / Short Video']);
        $this->actingAs($this->editor)
            ->postJson(route('kpi.content-calendar.add-item'), [
                'week_start_date' => '2026-11-16',
                'day_of_week' => 'Monday',
            ])
            ->assertCreated();

        // Tuesday is a No Reel (Stories Only) day
        $tuesday->update(['format' => SocialContentPlan::FORMAT_STORIES_ONLY]);

        // 1. Log 3 stories on Monday first
        $this->actingAs($this->editor)
            ->patchJson(route('kpi.content-calendar.daily-stories'), [
                'date' => '2026-11-16',
                'stories_count' => 3,
                'month_key' => '2026-11',
            ])
            ->assertOk()
            ->assertJsonPath('stories_count', 3);

        // 2. Save a long multi-line stories_plan (> 255 chars) WITHOUT sending stories_count -> count MUST stay 3!
        $longPlan = "Story 1: Morning salon prep & Arabic coffee welcome at Old Airport.\n"
            . "Story 2: Live keratin gloss application behind-the-scenes clip with stylist tip.\n"
            . "Story 3: Poll sticker asking clients their favorite winter hair shade (Espresso vs Caramel).\n"
            . "Story 4: Limited evening slots open today — direct WhatsApp booking sticker for both branches.";
        $this->assertGreaterThan(255, strlen($longPlan));

        $this->actingAs($this->editor)
            ->patchJson(route('kpi.content-calendar.daily-stories'), [
                'date' => '2026-11-16',
                'stories_plan' => $longPlan,
                'month_key' => '2026-11',
            ])
            ->assertOk()
            ->assertJsonPath('stories_count', 3)
            ->assertJsonPath('stories_plan', $longPlan);

        // 3. Click pill 4 (sending ONLY stories_count) -> stories_plan MUST NOT be wiped!
        $this->actingAs($this->editor)
            ->patchJson(route('kpi.content-calendar.daily-stories'), [
                'date' => '2026-11-16',
                'stories_count' => 4,
                'month_key' => '2026-11',
            ])
            ->assertOk()
            ->assertJsonPath('stories_count', 4)
            ->assertJsonPath('stories_plan', $longPlan);

        // 4. Save stories_plan + count on Tuesday's No Reel (Stories Only) day
        $tuePlan = "1. Client review repost\n2. Nail art close-up\n3. Open slots poll\n4. WhatsApp CTA";
        $this->actingAs($this->editor)
            ->patchJson(route('kpi.content-calendar.daily-stories'), [
                'date' => '2026-11-17',
                'stories_plan' => $tuePlan,
                'stories_count' => 4,
                'month_key' => '2026-11',
            ])
            ->assertOk()
            ->assertJsonPath('stories_count', 4)
            ->assertJsonPath('stories_plan', $tuePlan);

        // 5. Reload calendar page -> both plans render cleanly, and Monday's 2nd post does NOT duplicate the story plan textarea (strictly 7 total)
        $page = $this->actingAs($this->editor)
            ->get(route('kpi.content-calendar.index', ['week' => '2026-11-16']))
            ->assertOk();

        $page->assertSee('Morning salon prep')
            ->assertSee('Client review repost')
            ->assertSee('Stories Only');
        $this->assertSame(7, substr_count($page->getContent(), 'class="wcc-story-plan-input js-wcc-story-plan'));
    }

    public function test_calendar_html_removes_branch_and_assign_dropdowns_and_uses_day_and_stories_header(): void
    {
        $resp = $this->actingAs($this->editor)
            ->get(route('kpi.content-calendar.index', ['week' => '2026-11-16']))
            ->assertOk();

        $resp->assertSee('Day &amp; Stories', false)
            ->assertSee('No Reel (Stories Only)')
            ->assertSee('placeholder="Stories plan..."', false)
            ->assertDontSee('Day &amp; Assign', false)
            ->assertDontSee('data-field="branch"', false)
            ->assertDontSee('data-field="assigned_to"', false)
            ->assertDontSee('<option value="">Assign</option>', false)
            ->assertDontSee('All Branches');

        // Backend silently defaults branch to 'All Branches' and auto-assigns active Editor
        $monday = SocialContentPlan::where('week_start_date', '2026-11-16')->where('day_of_week', 'Monday')->firstOrFail();
        $this->assertSame('All Branches', $monday->branch);
        $this->assertSame($this->editor->id, $monday->assigned_user_id);
        $this->assertSame($this->editor->name, $monday->assigned_to);
    }

    public function test_month_bounded_calendar_clamps_december_week_1_and_week_5_strictly_within_december(): void
    {
        // 1. December Week 1: ?month=2026-12&week=2026-12-01 => 1 Dec – 6 Dec, 2026 (Tue–Sun, 6 days)
        $week1Resp = $this->actingAs($this->admin)
            ->get(route('kpi.content-calendar.index', ['month' => '2026-12', 'week' => '2026-12-01']))
            ->assertOk();

        $week1Resp->assertSee('1 Dec – 6 Dec, 2026')
            ->assertSee('0</strong>/6 Posted (<span id="wccExecutionPct">0%</span>)', false)
            ->assertSee('data-month-key="2026-12"', false)
            ->assertSee('TUESDAY')
            ->assertSee('01 Dec')
            ->assertSee('SUNDAY')
            ->assertSee('06 Dec')
            ->assertDontSee('30 Nov')
            ->assertDontSee('data-row-date="2026-11-30"', false)
            ->assertSee('week=2026-11-30&amp;month=2026-11', false)
            ->assertSee('week=2026-12-07&amp;month=2026-12', false);

        // Must NOT auto-seed 2026-11-30 in DB; must seed exact 6 December days under canonical Monday 2026-11-30
        $this->assertDatabaseMissing('social_content_plans', [
            'week_start_date' => '2026-11-30',
            'date' => '2026-11-30',
        ]);
        $this->assertSame(6, SocialContentPlan::where('week_start_date', '2026-11-30')->count());

        // 2. December final partial week: ?month=2026-12&week=2026-12-28 => 28 Dec – 31 Dec, 2026 (Mon–Thu, 4 days)
        $week5Resp = $this->actingAs($this->admin)
            ->get(route('kpi.content-calendar.index', ['month' => '2026-12', 'week' => '2026-12-28']))
            ->assertOk();

        $week5Resp->assertSee('28 Dec – 31 Dec, 2026')
            ->assertSee('0</strong>/4 Posted (<span id="wccExecutionPct">0%</span>)', false)
            ->assertSee('data-month-key="2026-12"', false)
            ->assertSee('MONDAY')
            ->assertSee('28 Dec')
            ->assertSee('THURSDAY')
            ->assertSee('31 Dec')
            ->assertDontSee('01 Jan')
            ->assertDontSee('data-row-date="2027-01-01"', false)
            ->assertSee('week=2027-01-01&amp;month=2027-01', false);

        $this->assertDatabaseMissing('social_content_plans', [
            'week_start_date' => '2026-12-28',
            'date' => '2027-01-01',
        ]);
        $this->assertSame(4, SocialContentPlan::where('week_start_date', '2026-12-28')->count());

        // Following Next > from 28 Dec – 31 Dec lands on 1 Jan – 3 Jan, 2027 with January 2027 monthly strip
        $janResp = $this->actingAs($this->admin)
            ->get(route('kpi.content-calendar.index', ['week' => '2027-01-01', 'month' => '2027-01']))
            ->assertOk();

        $janResp->assertSee('1 Jan – 3 Jan, 2027')
            ->assertSee('0</strong>/3 Posted (<span id="wccExecutionPct">0%</span>)', false)
            ->assertSee('data-month-key="2027-01"', false)
            ->assertSee('FRIDAY')
            ->assertSee('01 Jan')
            ->assertDontSee('31 Dec');
    }

    public function test_previous_link_from_december_week_1_lands_on_single_day_nov_30_with_november_kpis(): void
    {
        // Seed 2 posted videos in November 2026 so November monthly strip distinctly shows 2/25
        foreach (['2026-11-10' => 'Tuesday', '2026-11-11' => 'Wednesday'] as $dt => $dayName) {
            SocialContentPlan::create([
                'week_start_date' => '2026-11-09',
                'date' => $dt,
                'day_of_week' => $dayName,
                'assigned_user_id' => $this->editor->id,
                'focus' => "Nov Video {$dayName}",
                'format' => 'Reel / Short Video',
                'proof_url' => "https://instagram.com/reel/nov_{$dayName}",
                'status' => 'posted',
                'posted_at' => Carbon::parse("{$dt} 18:00:00", 'Asia/Qatar'),
                'on_time' => true,
            ]);
        }

        // Navigate via < Previous from 1 Dec – 6 Dec, 2026 => ?week=2026-11-30&month=2026-11
        $nov30Resp = $this->actingAs($this->admin)
            ->get(route('kpi.content-calendar.index', ['week' => '2026-11-30', 'month' => '2026-11']))
            ->assertOk();

        $nov30Resp->assertSee('30 Nov, 2026')
            ->assertDontSee('30 Nov – 30 Nov, 2026')
            ->assertSee('0</strong>/1 Posted (<span id="wccExecutionPct">0%</span>)', false)
            ->assertSee('MONDAY')
            ->assertSee('30 Nov')
            ->assertDontSee('01 Dec')
            ->assertDontSee('data-row-date="2026-12-01"', false)
            ->assertSee('data-month-key="2026-11"', false)
            ->assertSee('<strong id="wccMonthlyVideosPosted">2</strong>', false)
            ->assertSee('week=2026-11-29&amp;month=2026-11', false)
            ->assertSee('week=2026-12-01&amp;month=2026-12', false)
            ->assertSee(route('kpi.social-media.index', ['month' => '2026-11']), false);

        // Only 2026-11-30 seeded for canonical Monday 2026-11-30 — zero December rows leaked!
        $this->assertSame(1, SocialContentPlan::where('week_start_date', '2026-11-30')->count());
        $this->assertDatabaseHas('social_content_plans', [
            'week_start_date' => '2026-11-30',
            'date' => '2026-11-30',
        ]);
    }

    public function test_deleting_december_week_1_slice_preserves_november_30_records_and_content_hub_link_clamps_to_dec_1(): void
    {
        // Seed a posted November 30 record (canonical Monday 2026-11-30)
        $nov30 = SocialContentPlan::create([
            'week_start_date' => '2026-11-30',
            'date' => '2026-11-30',
            'day_of_week' => 'Monday',
            'assigned_user_id' => $this->editor->id,
            'focus' => 'Protected Nov 30 Finale Reel',
            'format' => 'Reel / Short Video',
            'proof_url' => 'https://instagram.com/reel/nov30_protected',
            'status' => 'posted',
            'posted_at' => Carbon::create(2026, 11, 30, 18, 0, 0, 'Asia/Qatar'),
            'on_time' => true,
        ]);

        // Open 1 Dec – 6 Dec, 2026 -> seeds 6 December rows while showing 0/6 Posted (NOT 1/7!)
        $dec1Resp = $this->actingAs($this->admin)
            ->get(route('kpi.content-calendar.index', ['month' => '2026-12', 'week' => '2026-12-01']))
            ->assertOk();

        $dec1Resp->assertSee('1 Dec – 6 Dec, 2026')
            ->assertSee('0</strong>/6 Posted (<span id="wccExecutionPct">0%</span>)', false)
            ->assertDontSee('Protected Nov 30 Finale Reel');

        // Delete the 1 Dec – 6 Dec, 2026 slice
        $this->actingAs($this->admin)
            ->delete(route('kpi.content-calendar.destroy-week'), [
                'week_start_date' => '2026-12-01',
                'month' => '2026-12',
            ])
            ->assertRedirect(route('kpi.content-calendar.index', ['week' => '2026-12-01', 'month' => '2026-12']))
            ->assertSessionHas('success', 'Success: Content calendar for 1 Dec – 6 Dec, 2026 has been deleted.');

        // All 6 December rows are deleted, while November 30 remains 100% untouched!
        $this->assertDatabaseHas('social_content_plans', [
            'id' => $nov30->id,
            'date' => '2026-11-30',
            'focus' => 'Protected Nov 30 Finale Reel',
            'status' => 'posted',
        ]);
        $this->assertSame(1, SocialContentPlan::where('week_start_date', '2026-11-30')->count());

        // Content Hub card for December 2026 (while today is Nov 20, 2026) links to week=2026-12-01 (NEVER week=2026-11-30)
        $hubResp = $this->actingAs($this->admin)
            ->get(route('kpi.social-media.index', ['month' => '2026-12', 'specialist' => $this->editor->id]))
            ->assertOk();

        $hubResp->assertSee('month=2026-12', false)
            ->assertSee('week=2026-12-01', false)
            ->assertDontSee('week=2026-11-30', false);
    }
}
