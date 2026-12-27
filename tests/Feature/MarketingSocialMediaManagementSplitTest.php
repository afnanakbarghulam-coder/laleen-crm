<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\SocialMediaDmSpotCheck;
use App\Models\SocialMediaInfluencerCollab;
use App\Models\SocialMediaKpiSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class MarketingSocialMediaManagementSplitTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $opsLead;
    private User $editor;
    private User $agentA;
    private User $agentB;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2026, 11, 20, 12, 0, 0, 'Asia/Qatar'));

        $this->admin = User::factory()->create([
            'name' => 'Afnan Admin',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->opsLead = User::factory()->create([
            'name' => 'Arbab Ops Lead',
            'role' => 'ops_lead',
            'permissions' => User::defaultPermissionsForRole('ops_lead'),
            'is_active' => true,
        ]);

        $this->editor = User::factory()->create([
            'name' => 'Sana Editor',
            'role' => 'social_media_editor',
            'permissions' => User::defaultPermissionsForRole('social_media_editor'),
            'is_active' => true,
        ]);

        $this->agentA = User::factory()->create([
            'name' => 'Aya Agent',
            'role' => 'social_media_agent',
            'permissions' => User::defaultPermissionsForRole('social_media_agent'),
            'is_active' => true,
        ]);

        $this->agentB = User::factory()->create([
            'name' => 'Lina Agent',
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

    public function test_marketing_hub_renders_three_top_level_folders_with_role_accurate_visibility(): void
    {
        foreach ([$this->admin, $this->opsLead] as $leader) {
            foreach (['/marketing', route('kpi.marketing.index')] as $url) {
                $resp = $this->actingAs($leader)->get($url)->assertOk();
                $resp->assertSee('Manage content production, social media management, and paid advertising campaigns.')
                    ->assertSeeInOrder(['Content', 'Social Media Management', 'Ads'])
                    ->assertSee('Monthly content calendar for Laleen Beauty Salon and Laleen Rituals.')
                    ->assertSee('Influencer collaborations, DM &amp; comment checks, and qualified inbound queries.', false)
                    ->assertSee('Paid ad conversion reports and monthly creative testing plans.')
                    ->assertSee(route('kpi.social-media.index'), false)
                    ->assertSee(route('marketing.social-media-management.index'), false)
                    ->assertSee(route('marketing.ads.index'), false);

                $this->assertSame(3, substr_count($resp->getContent(), 'mkt-pillar-card"'));
            }
        }

        // Social Media Editor sees Content cleanly (no SMM or Ads clutter on Marketing hub)
        $editorResp = $this->actingAs($this->editor)->get('/marketing')->assertOk();
        $editorResp->assertSee('Content')
            ->assertSee(route('kpi.social-media.index'), false)
            ->assertDontSee(route('marketing.social-media-management.index'), false)
            ->assertDontSee(route('marketing.ads.index'), false);
        $this->assertSame(1, substr_count($editorResp->getContent(), 'mkt-pillar-card"'));

        // Social Media Agent sees Social Media Management cleanly (no Content or Ads clutter on Marketing hub)
        $agentResp = $this->actingAs($this->agentA)->get('/marketing')->assertOk();
        $agentResp->assertSee('Social Media Management')
            ->assertSee(route('marketing.social-media-management.index'), false)
            ->assertDontSee(route('kpi.social-media.index'), false)
            ->assertDontSee(route('marketing.ads.index'), false);
        $this->assertSame(1, substr_count($agentResp->getContent(), 'mkt-pillar-card"'));
    }

    public function test_content_hub_renders_only_three_content_production_cards_and_excludes_moved_cards(): void
    {
        $month = '2026-11';

        $resp = $this->actingAs($this->admin)
            ->get(route('kpi.social-media.index', ['month' => $month, 'specialist' => $this->editor->id]))
            ->assertOk();

        $resp->assertSee('<h1 class="sm-display-title">Content</h1>', false)
            ->assertSee('Manage 30-day Reels and Story schedules for Laleen Beauty Salon and Laleen Rituals.')
            ->assertSee('Monthly Content Calendar')
            ->assertSee('Laleen Beauty Salon')
            ->assertSee('Laleen Rituals')
            ->assertDontSee('Graphic Posts')
            ->assertDontSee('Asset Management')
            ->assertDontSee('Influencer Collaborations')
            ->assertDontSee('DM &amp; Comment Management', false)
            ->assertDontSee('Qualified Inbound Queries')
            ->assertSee('Sana Editor')
            ->assertSee(route('kpi.hub', ['month' => $month, 'specialist' => $this->editor->id]));

        $this->assertSame(1, substr_count($resp->getContent(), 'class="sm-ws-card sm-ws-featured"'));
    }

    public function test_social_media_management_hub_renders_live_metrics_filters_by_agent_and_month_and_saves_settings_back(): void
    {
        $month = '2026-11';

        // Seed live data for Agent A in 2026-11: 1 qualified Old Airport influencer, 2 DM checks, 3 qualified organic leads
        SocialMediaInfluencerCollab::create([
            'specialist_id' => $this->agentA->id,
            'month_key' => $month,
            'branch' => 'old_airport',
            'influencer_name' => 'Doha Style',
            'platform' => 'instagram',
            'approval_status' => SocialMediaInfluencerCollab::APPROVAL_APPROVED,
            'audience_approved_by_management' => true,
            'posted_within_72h_with_link' => true,
            'clean_video_saved_to_drive' => true,
            'approved_by' => $this->admin->id,
            'created_by' => $this->agentA->id,
        ]);

        foreach (['2026-11-05', '2026-11-12'] as $checkDate) {
            SocialMediaDmSpotCheck::create([
                'check_date' => $checkDate,
                'month_key' => $month,
                'specialist_id' => $this->agentA->id,
                'platforms_checked' => ['instagram', 'tiktok'],
                'within_15_min' => true,
                'whatsapp_routed_100' => true,
                'passed' => true,
                'checked_by' => $this->admin->id,
            ]);
        }

        // Seed different live data for Agent B: 0 influencers, 1 DM check
        SocialMediaDmSpotCheck::create([
            'check_date' => '2026-11-14',
            'month_key' => $month,
            'specialist_id' => $this->agentB->id,
            'platforms_checked' => ['instagram'],
            'within_15_min' => true,
            'whatsapp_routed_100' => true,
            'passed' => true,
            'checked_by' => $this->admin->id,
        ]);

        foreach ([1, 2, 3] as $n) {
            Lead::create([
                'phone' => '+9745588000' . $n,
                'category' => 'inquiry',
                'categories' => ['inquiry'],
                'source' => 'organic_instagram',
                'needful_done' => 'yes',
                'inbound_qualification_status' => Lead::INBOUND_QUAL_QUALIFIED,
            ]);
        }

        // Agent A view via ?staff_id= alias + ?month=
        $respA = $this->actingAs($this->admin)
            ->get(route('marketing.social-media-management.index', ['month' => $month, 'staff_id' => $this->agentA->id]))
            ->assertOk();

        $respA->assertSee('<h1 class="sm-display-title">Social Media Management</h1>', false)
            ->assertSee('Manage influencer collaborations, DM &amp; comment checks, and qualified inbound queries.', false)
            ->assertSeeInOrder(['Influencer Collaborations', 'DM &amp; Comment Management', 'Qualified Inbound Queries'], false)
            ->assertDontSee('Weekly Content Calendar')
            ->assertDontSee('Graphic Posts')
            ->assertDontSee('Asset Management')
            ->assertSee('Old Airport 1/2 · Al Wakrah 0/2')
            ->assertSee('2 checks this month')
            ->assertSee('3 qualified queries')
            ->assertSee('Aya Agent')
            ->assertSee('Lina Agent')
            ->assertSee(route('kpi.social-media.influencers', ['month' => $month, 'specialist' => $this->agentA->id]))
            ->assertSee(route('kpi.social-media.dm-management', ['month' => $month, 'specialist' => $this->agentA->id]))
            ->assertSee(route('kpi.social-media.inbound-queries', ['month' => $month, 'specialist' => $this->agentA->id]))
            ->assertSee(route('kpi.hub', ['month' => $month, 'specialist' => $this->agentA->id]));

        $this->assertSame(3, substr_count($respA->getContent(), 'sm-ws-card"'));

        // Switching to Agent B updates counters & card links cleanly
        $respB = $this->actingAs($this->admin)
            ->get(route('marketing.social-media-management.index', ['month' => $month, 'specialist' => $this->agentB->id]))
            ->assertOk();

        $respB->assertSee('Old Airport 0/2 · Al Wakrah 0/2')
            ->assertSee('1 check this month')
            ->assertSee(route('kpi.social-media.influencers', ['month' => $month, 'specialist' => $this->agentB->id]));

        // Saving Settings from Social Media Management redirects back to Social Media Management preserving month & staff
        $this->actingAs($this->admin)
            ->post(route('kpi.social-media.settings.save'), [
                'month_key' => $month,
                'return_to' => 'social_media_management',
                'return_specialist' => $this->agentB->id,
                'employment_stage' => SocialMediaKpiSetting::STAGE_PROBATION,
                'min_offer_stories_per_day' => 2,
                'influencers_per_branch_target' => 3,
            ])
            ->assertRedirect(route('marketing.social-media-management.index', [
                'month' => $month,
                'specialist' => $this->agentB->id,
            ]));
    }

    public function test_moved_modules_link_back_to_social_media_management_preserving_month_and_staff_and_existing_permissions(): void
    {
        $month = '2026-11';
        $expectedSmmBack = route('marketing.social-media-management.index', [
            'month' => $month,
            'specialist' => $this->agentB->id,
        ]);

        foreach ([
            route('kpi.social-media.influencers', ['month' => $month, 'specialist' => $this->agentB->id]),
            route('kpi.social-media.dm-management', ['month' => $month, 'specialist' => $this->agentB->id]),
            route('kpi.social-media.inbound-queries', ['month' => $month, 'specialist' => $this->agentB->id]),
            '/marketing/social-media-management/influencers?month=' . $month . '&specialist=' . $this->agentB->id,
            '/marketing/social-media-management/dm-management?month=' . $month . '&specialist=' . $this->agentB->id,
            '/marketing/social-media-management/inbound-queries?month=' . $month . '&specialist=' . $this->agentB->id,
        ] as $movedUrl) {
            $this->actingAs($this->admin)
                ->get($movedUrl)
                ->assertOk()
                ->assertSee('<i class="bx bx-left-arrow-alt"></i> Social Media Management', false)
                ->assertSee($expectedSmmBack);
        }

        // Content sub-modules still point back to Content preserving month & selected editor
        $expectedContentBack = route('kpi.social-media.index', [
            'month' => $month,
            'specialist' => $this->editor->id,
        ]);

        foreach ([
            route('kpi.social-media.content-execution', ['month' => $month, 'specialist' => $this->editor->id]),
            route('kpi.social-media.asset-management', ['month' => $month, 'specialist' => $this->editor->id]),
        ] as $contentSubUrl) {
            $this->actingAs($this->admin)
                ->get($contentSubUrl)
                ->assertOk()
                ->assertSee('<i class="bx bx-left-arrow-alt"></i> Content', false)
                ->assertSee($expectedContentBack);
        }

        // Existing role write permissions remain intact: Editor cannot create influencers (403), Agent can (200)
        $this->actingAs($this->editor)
            ->get(route('kpi.social-media.influencers.create', ['month' => $month]))
            ->assertForbidden();

        $this->actingAs($this->agentA)
            ->get(route('kpi.social-media.influencers.create', ['month' => $month]))
            ->assertOk();
    }
}
