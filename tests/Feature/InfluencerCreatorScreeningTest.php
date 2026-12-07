<?php

namespace Tests\Feature;

use App\Models\SocialMediaInfluencerCollab;
use App\Models\Staff;
use App\Models\User;
use App\Support\SocialMediaKpiScoreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class InfluencerCreatorScreeningTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $socialAgent;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-20 14:00:00', 'Asia/Qatar'));

        $this->admin = User::factory()->create([
            'name' => 'Afnan Admin',
            'email' => 'admin.screening@laleen.qa',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->socialAgent = User::factory()->create([
            'name' => 'Laila Al-Kuwari',
            'email' => 'laila.screening@laleen.qa',
            'role' => 'social_media_agent',
            'permissions' => User::defaultPermissionsForRole('social_media_agent'),
            'is_active' => true,
        ]);

        Staff::create([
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

    public function test_create_form_renders_creator_screening_and_shoot_details_section(): void
    {
        $this->actingAs($this->socialAgent)
            ->get('/marketing/social-media-management/influencers/create?month=2026-11')
            ->assertOk()
            ->assertSee('Creator Screening &amp; Shoot Details', false)
            ->assertSee('On-Camera Presence &amp; Brand Fit', false)
            ->assertSee('Hair Length (For Hair Services)')
            ->assertSee('Spoken Communication &amp; Language', false)
            ->assertSee('Shoot Dress Code')
            ->assertSee('name="brand_aesthetic_fit"', false)
            ->assertSee('name="hair_length"', false)
            ->assertSee('name="spoken_language"', false)
            ->assertSee('name="shoot_dress_code"', false)
            ->assertSee('name="dress_code_confirmed"', false)
            ->assertSee('Strong Brand Fit')
            ->assertSee('Moderate Fit')
            ->assertSee('Not a Fit')
            ->assertSee('N/A (Non-Hair Service)')
            ->assertSee('Medium (Shoulder-Length)')
            ->assertSee('Extra Long')
            ->assertSee('Fluent English &amp; Urdu', false)
            ->assertSee('Visual Only (No Speaking)')
            ->assertSee('e.g., Solid neutral tones (white, beige, black, blush) — no busy prints');
    }

    public function test_create_update_and_display_persist_all_five_screening_fields(): void
    {
        $month = '2026-11';

        $createResponse = $this->actingAs($this->socialAgent)
            ->post(route('kpi.social-media.influencers.store'), [
                'month_key' => $month,
                'specialist_id' => $this->socialAgent->id,
                'branch' => 'old_airport',
                'influencer_name' => 'Noor Al-Thani',
                'handle' => '@noor.beauty.qa',
                'platform' => 'instagram',
                'follower_engagement' => '52k · 4.1% ER',
                'brand_aesthetic_fit' => 'strong_fit',
                'hair_length' => 'long',
                'spoken_language' => 'english_urdu',
                'shoot_dress_code' => 'Solid neutral tones (cream, beige, blush) — no busy prints',
                'dress_code_confirmed' => '1',
                'visit_date' => '2026-11-24',
                'service_1' => 'Keratin Smoothing',
            ]);

        $collab = SocialMediaInfluencerCollab::firstOrFail();
        $createResponse->assertRedirect(route('kpi.social-media.influencers', ['month' => $month]));

        $this->assertSame('strong_fit', $collab->brand_aesthetic_fit);
        $this->assertSame('long', $collab->hair_length);
        $this->assertSame('english_urdu', $collab->spoken_language);
        $this->assertSame('Solid neutral tones (cream, beige, blush) — no busy prints', $collab->shoot_dress_code);
        $this->assertTrue($collab->dress_code_confirmed);
        $this->assertSame(SocialMediaInfluencerCollab::APPROVAL_PENDING, $collab->approval_status);

        // Detail/approval view renders saved screening details cleanly BEFORE approval
        $this->actingAs($this->admin)
            ->get(route('kpi.social-media.influencers.show', $collab))
            ->assertOk()
            ->assertSee('Creator Screening &amp; Shoot Details', false)
            ->assertSee('Strong Brand Fit')
            ->assertSee('Long')
            ->assertSee('Fluent English &amp; Urdu', false)
            ->assertSee('Solid neutral tones (cream, beige, blush) — no busy prints')
            ->assertSee('Confirmed');

        // List view renders subtle metadata pills for quick scanning
        $this->actingAs($this->admin)
            ->get(route('kpi.social-media.influencers', ['month' => $month]))
            ->assertOk()
            ->assertSee('Noor Al-Thani')
            ->assertSee('Strong Brand Fit')
            ->assertSee('Fluent English &amp; Urdu', false)
            ->assertSee('Hair: Long')
            ->assertSee('Dress Code');

        // Edit form pre-populates values cleanly
        $this->actingAs($this->socialAgent)
            ->get(route('kpi.social-media.influencers.edit', $collab))
            ->assertOk()
            ->assertSee('Creator Screening &amp; Shoot Details', false)
            ->assertSee('Solid neutral tones (cream, beige, blush) — no busy prints');

        // Update all 5 fields including unchecking dress_code_confirmed (0 -> false)
        $this->actingAs($this->socialAgent)
            ->patch(route('kpi.social-media.influencers.update', $collab), [
                '_form_edit' => '1',
                'month_key' => $month,
                'branch' => 'wakrah',
                'influencer_name' => 'Noor Al-Thani',
                'handle' => '@noor.beauty.qa',
                'platform' => 'tiktok',
                'brand_aesthetic_fit' => 'moderate_fit',
                'hair_length' => 'na',
                'spoken_language' => 'visual_only',
                'shoot_dress_code' => 'All-black luxury minimalist attire',
                'dress_code_confirmed' => '0',
                'visit_date' => '2026-11-25',
            ])
            ->assertRedirect(route('kpi.social-media.influencers', ['month' => $month]));

        $collab->refresh();
        $this->assertSame('moderate_fit', $collab->brand_aesthetic_fit);
        $this->assertSame('na', $collab->hair_length);
        $this->assertSame('visual_only', $collab->spoken_language);
        $this->assertSame('All-black luxury minimalist attire', $collab->shoot_dress_code);
        $this->assertFalse($collab->dress_code_confirmed);

        // Detail view reflects updated values + Pending Confirmation state
        $this->actingAs($this->admin)
            ->get(route('kpi.social-media.influencers.show', $collab))
            ->assertOk()
            ->assertSee('Moderate Fit')
            ->assertSee('N/A (Non-Hair Service)')
            ->assertSee('Visual Only (No Speaking)')
            ->assertSee('All-black luxury minimalist attire')
            ->assertSee('Pending Confirmation');

        // Re-confirm dress code as admin, approve collab, then submit post-approval deliverables
        // and confirm dress_code_confirmed is NOT clobbered to false
        $collab->update(['dress_code_confirmed' => true]);
        $this->actingAs($this->admin)
            ->patch(route('kpi.social-media.influencers.approve', $collab), [
                'approval_status' => SocialMediaInfluencerCollab::APPROVAL_APPROVED,
            ])
            ->assertRedirect();

        $this->actingAs($this->socialAgent)
            ->patch(route('kpi.social-media.influencers.update', $collab), [
                '_deliverables_submit' => '1',
                'live_post_url' => 'https://instagram.com/reel/noor-keratin-123',
                'drive_folder_url' => 'https://drive.google.com/drive/folders/noor-raw-123',
                'posted_within_72h_with_link' => '1',
                'clean_video_saved_to_drive' => '1',
            ])
            ->assertRedirect();

        $collab->refresh();
        $this->assertTrue($collab->dress_code_confirmed);
        $this->assertTrue($collab->is_qualified);
    }

    public function test_invalid_screening_enum_values_are_rejected_and_legacy_null_records_render_cleanly(): void
    {
        $month = '2026-11';

        $this->actingAs($this->socialAgent)
            ->post(route('kpi.social-media.influencers.store'), [
                'month_key' => $month,
                'branch' => 'old_airport',
                'influencer_name' => 'Bad Enum Creator',
                'platform' => 'instagram',
                'brand_aesthetic_fit' => 'invalid_fit',
                'hair_length' => 'super_duper_long',
                'spoken_language' => 'klingon',
            ])
            ->assertSessionHasErrors(['brand_aesthetic_fit', 'hair_length', 'spoken_language']);

        // Legacy / minimal record with all 5 fields omitted (null / false)
        $this->actingAs($this->socialAgent)
            ->post(route('kpi.social-media.influencers.store'), [
                'month_key' => $month,
                'branch' => 'old_airport',
                'influencer_name' => 'Legacy Minimal Creator',
                'platform' => 'instagram',
                'visit_date' => '2026-11-22',
            ])
            ->assertRedirect();

        $legacy = SocialMediaInfluencerCollab::where('influencer_name', 'Legacy Minimal Creator')->firstOrFail();
        $this->assertNull($legacy->brand_aesthetic_fit);
        $this->assertNull($legacy->hair_length);
        $this->assertNull($legacy->spoken_language);
        $this->assertNull($legacy->shoot_dress_code);
        $this->assertFalse($legacy->dress_code_confirmed);
        $this->assertFalse($legacy->hasScreeningDetails());

        // Detail & list views render cleanly with zero clutter for legacy records
        $this->actingAs($this->admin)
            ->get(route('kpi.social-media.influencers.show', $legacy))
            ->assertOk()
            ->assertSee('Legacy Minimal Creator')
            ->assertDontSee('Creator Screening &amp; Shoot Details', false);

        $this->actingAs($this->admin)
            ->get(route('kpi.social-media.influencers', ['month' => $month]))
            ->assertOk()
            ->assertSee('Legacy Minimal Creator');
    }

    public function test_screening_fields_do_not_affect_four_per_month_influencer_kpi_calculation(): void
    {
        $month = '2026-11';
        $service = app(SocialMediaKpiScoreService::class);

        $configs = [
            ['branch' => 'old_airport', 'fit' => 'strong_fit', 'hair' => 'long', 'lang' => 'english_urdu', 'code' => 'White / beige', 'confirmed' => true],
            ['branch' => 'old_airport', 'fit' => null, 'hair' => null, 'lang' => null, 'code' => null, 'confirmed' => false],
            ['branch' => 'wakrah', 'fit' => 'moderate_fit', 'hair' => 'medium', 'lang' => 'arabic', 'code' => 'Blush pink solid', 'confirmed' => true],
            ['branch' => 'wakrah', 'fit' => 'not_a_fit', 'hair' => 'na', 'lang' => 'visual_only', 'code' => null, 'confirmed' => false],
        ];

        foreach ($configs as $idx => $cfg) {
            SocialMediaInfluencerCollab::create([
                'month_key' => $month,
                'specialist_id' => $this->socialAgent->id,
                'branch' => $cfg['branch'],
                'influencer_name' => "Creator {$idx}",
                'handle' => "@creator{$idx}",
                'platform' => 'instagram',
                'brand_aesthetic_fit' => $cfg['fit'],
                'hair_length' => $cfg['hair'],
                'spoken_language' => $cfg['lang'],
                'shoot_dress_code' => $cfg['code'],
                'dress_code_confirmed' => $cfg['confirmed'],
                'visit_date' => '2026-11-18',
                'audience_approved_by_management' => true,
                'posted_within_72h_with_link' => true,
                'clean_video_saved_to_drive' => true,
                'approved_by' => $this->admin->id,
                'created_by' => $this->socialAgent->id,
            ]);
        }

        $scorecard = $service->buildAgentScorecard($month, $this->socialAgent);
        $pillar = $scorecard['pillars']['influencers'];

        $this->assertSame(4, $pillar['qualified_capped']);
        $this->assertSame(4, $pillar['total_target']);
        $this->assertSame(2, $pillar['old_airport_qualified']);
        $this->assertSame(2, $pillar['wakrah_qualified']);
        $this->assertEquals(30.0, $pillar['points']);
    }
}
