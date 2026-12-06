<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\SocialMediaInfluencerCollab;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class MarketingContentOpenAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 11, 20, 12, 0, 0, 'Asia/Qatar'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_unauthenticated_guests_are_redirected_to_login_from_marketing_content_routes(): void
    {
        $guestPaths = [
            '/kpis/social-media-kpis',
            '/kpis/social-media-kpis/asset-management',
            '/kpis/social-media-kpis/content-execution',
            '/kpis/social-media-kpis/graphic-posts',
            '/kpis/social-media-kpis/dm-management',
            '/kpis/social-media-kpis/influencers',
            '/kpis/social-media-kpis/inbound-queries',
            '/kpis/social-media-kpis/content-calendar',
            '/kpis/content-calendar',
            '/kpis/content',
            '/marketing/content',
            '/marketing/content/graphic-posts',
            '/marketing/content/content-calendar',
            '/marketing/social-media-management',
            '/kpis/social-media-management',
            '/marketing/social-media-kpis',
            '/marketing/social-media-kpis/content-calendar',
        ];

        foreach ($guestPaths as $path) {
            $this->get($path)->assertRedirect(route('login'));
        }
    }

    public function test_all_authenticated_roles_can_access_marketing_content_workspace_and_sibling_views(): void
    {
        $editor = User::factory()->create([
            'name' => 'Sana Editor',
            'email' => 'sana.open@laleen.qa',
            'role' => 'social_media_editor',
            'permissions' => User::defaultPermissionsForRole('social_media_editor'),
            'is_active' => true,
        ]);

        $socialAgent = User::factory()->create([
            'name' => 'Aya Agent',
            'email' => 'aya.open@laleen.qa',
            'role' => 'social_media_agent',
            'permissions' => User::defaultPermissionsForRole('social_media_agent'),
            'is_active' => true,
        ]);

        $collab = SocialMediaInfluencerCollab::create([
            'specialist_id' => $socialAgent->id,
            'month_key' => '2026-11',
            'branch' => 'old_airport',
            'influencer_name' => 'Noor Doha',
            'platform' => 'instagram',
            'approval_status' => SocialMediaInfluencerCollab::APPROVAL_APPROVED,
        ]);

        $roles = [
            'admin',
            'ops_lead',
            'manager',
            'sales_coordinator',
            'salon_manager',
            'agent',
            'marketing_specialist',
            'social_media_editor',
            'social_media_agent',
            'legal_team',
            'staff',
            'salon_staff',
        ];

        $workspacePaths = [
            '/kpis/social-media-kpis',
            '/kpis/social-media-kpis/asset-management',
            '/kpis/social-media-kpis/content-execution',
            '/kpis/social-media-kpis/graphic-posts',
            '/kpis/social-media-kpis/dm-management',
            '/kpis/social-media-kpis/influencers',
            '/kpis/social-media-kpis/influencers/' . $collab->id,
            '/kpis/social-media-kpis/inbound-queries',
            '/kpis/social-media-kpis/content-calendar',
            '/kpis/content-calendar',
            '/marketing/content',
            '/marketing/content/graphic-posts',
            '/marketing/content/content-calendar',
            '/marketing/social-media-management',
            '/kpis/social-media-management',
            '/marketing/social-media-kpis',
            '/marketing/social-media-kpis/content-calendar',
        ];

        foreach ($roles as $idx => $role) {
            $user = User::factory()->create([
                'name' => "Role {$role}",
                'email' => "open.{$role}.{$idx}@laleen.qa",
                'role' => $role,
                'permissions' => User::defaultPermissionsForRole($role),
                'is_active' => true,
            ]);

            if ($role === 'salon_staff') {
                Staff::create([
                    'name' => $user->name,
                    'email' => $user->email,
                    'branch' => 'Old Airport',
                    'role' => 'Stylist',
                    'status' => 'active',
                    'user_id' => $user->id,
                ]);
            }

            foreach ($workspacePaths as $path) {
                $response = $this->actingAs($user)->get($path);
                $response->assertOk();
                $response->assertDontSee('You do not have permission to access Marketing Content workspaces.');
            }

            // /kpis/content cleanly redirects to /kpis/content-calendar for every authenticated role
            $this->actingAs($user)
                ->get('/kpis/content')
                ->assertRedirect(route('kpi.content-calendar.index'));

            // Sidebar navigation for roles without Operations access exposes direct Marketing Content link
            if (!$user->canView('operations')) {
                $hubHtml = $this->actingAs($user)->get('/kpis/social-media-kpis')->assertOk();
                $hubHtml->assertSee('Marketing Content');
                $hubHtml->assertSee(route('marketing.content.index'), false);
                $hubHtml->assertDontSee(route('kpi.marketing.index'), false);
            }

            // Salon Staff Portal topbar links directly to Marketing Content, and Marketing Content links back to My Profile
            if ($role === 'salon_staff') {
                $this->actingAs($user)
                    ->get(route('portal.profile'))
                    ->assertOk()
                    ->assertSee('Marketing Content')
                    ->assertSee(route('marketing.content.index'), false);

                $this->actingAs($user)
                    ->get('/kpis/social-media-kpis')
                    ->assertOk()
                    ->assertSee('My Profile')
                    ->assertSee(route('portal.profile'), false);
            }
        }
    }

    public function test_unrelated_admin_only_and_mutation_guards_remain_strictly_403_for_non_admins(): void
    {
        $chatAgent = User::factory()->create([
            'name' => 'Zoya Agent',
            'email' => 'zoya.guard@laleen.qa',
            'role' => 'agent',
            'permissions' => User::defaultPermissionsForRole('agent'),
            'is_active' => true,
        ]);

        $salonStaff = User::factory()->create([
            'name' => 'Mona Stylist',
            'email' => 'mona.guard@laleen.qa',
            'role' => 'salon_staff',
            'permissions' => User::defaultPermissionsForRole('salon_staff'),
            'is_active' => true,
        ]);

        Staff::create([
            'name' => $salonStaff->name,
            'email' => $salonStaff->email,
            'branch' => 'Old Airport',
            'role' => 'Stylist',
            'status' => 'active',
            'user_id' => $salonStaff->id,
        ]);

        $socialEditor = User::factory()->create([
            'name' => 'Sana Guard',
            'email' => 'sana.guard@laleen.qa',
            'role' => 'social_media_editor',
            'permissions' => User::defaultPermissionsForRole('social_media_editor'),
            'is_active' => true,
        ]);

        $lead = Lead::create([
            'customer_name' => 'Guard Lead',
            'phone' => '+97455001122',
            'source' => 'whatsapp',
            'status' => 'pending',
            'category' => 'Inquiry',
        ]);

        // 1. Admin-only Bulk Lead Delete stays 403 for non-admins
        $this->actingAs($chatAgent)
            ->delete(route('leads.bulk-destroy'), ['ids' => [$lead->id]])
            ->assertForbidden();

        // 2. Finance / Revenue stays 403 for non-finance roles
        $this->actingAs($chatAgent)->get('/revenue')->assertForbidden();
        $this->actingAs($salonStaff)->get('/revenue')->assertForbidden();

        // 3. Paid Ads stays 403 for social media roles and salon staff
        $this->actingAs($socialEditor)->get('/marketing/ads')->assertForbidden();
        $this->actingAs($socialEditor)->get('/kpis/ads')->assertForbidden();
        $this->actingAs($salonStaff)->get('/marketing/ads')->assertForbidden();

        // 4. Salon staff remain isolated from unrelated CRM operational modules
        foreach (['/dashboard', '/leads', '/appointments', '/kpis', '/operations', '/staffs'] as $blockedPath) {
            $this->actingAs($salonStaff)->get($blockedPath)->assertForbidden();
        }

        // 5. Non-manager / non-specialist roles cannot mutate Marketing Content settings, audits, graphics, or calendar
        foreach ([$chatAgent, $salonStaff] as $readOnlyUser) {
            $this->actingAs($readOnlyUser)
                ->post(route('kpi.social-media.settings.save'), ['month_key' => '2026-11'])
                ->assertForbidden();

            $this->actingAs($readOnlyUser)
                ->post(route('kpi.social-media.drive-audits.store'), ['audit_date' => '2026-11-20'])
                ->assertForbidden();

            $this->actingAs($readOnlyUser)
                ->post(route('kpi.social-media.graphic-posts.store'), ['service_name' => 'Keratin'])
                ->assertForbidden();

            $this->actingAs($readOnlyUser)
                ->post(route('kpi.social-media.influencers.store'), ['influencer_name' => 'Test'])
                ->assertForbidden();

            $this->actingAs($readOnlyUser)
                ->delete(route('kpi.content-calendar.destroy-week'), ['week_start_date' => '2026-11-16'])
                ->assertForbidden();
        }
    }
}
