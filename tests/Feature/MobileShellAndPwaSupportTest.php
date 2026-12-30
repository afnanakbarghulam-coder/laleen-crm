<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Customer;
use App\Models\EaManagementMessage;
use App\Models\EaManagementThread;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class MobileShellAndPwaSupportTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_layouts_and_login_include_mobile_shell_safe_area_and_pwa_tags(): void
    {
        // 1. Guest Login view carries PWA meta & safe-area viewport
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('viewport-fit=cover', false)
            ->assertSee('manifest.webmanifest', false)
            ->assertSee('name="apple-mobile-web-app-title" content="Laleen Ops"', false);

        $admin = User::factory()->create([
            'name' => 'Afnan Akbar',
            'email' => 'afnan@laleen.qa',
            'role' => 'admin',
            'is_active' => true,
        ]);

        // 2. Authenticated Dashboard (main layouts.app shell)
        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('viewport-fit=cover', false)
            ->assertSee('manifest.webmanifest', false)
            ->assertSee('name="theme-color" content="#140E0E"', false)
            ->assertSee('name="apple-mobile-web-app-capable" content="yes"', false)
            ->assertSee('name="apple-mobile-web-app-status-bar-style" content="black-translucent"', false)
            ->assertSee('name="apple-mobile-web-app-title" content="Laleen Ops"', false)
            ->assertSee('icons/apple-touch-icon.png', false)
            ->assertSee('sw.js', false)
            ->assertSee('id="mobileMenuOpenBtn"', false)
            ->assertSee('id="mobileHeaderBrand"', false)
            ->assertSee('id="mobileSidebarCloseBtn"', false)
            ->assertSee('id="laleenMobileDrawerBackdrop"', false);

        // 3. Authenticated AI Chief of Staff Command Center
        $this->actingAs($admin)
            ->get(route('command-center.index'))
            ->assertOk()
            ->assertSee('id="mobileMenuOpenBtn"', false)
            ->assertSee('manifest.webmanifest', false);
    }

    public function test_pwa_manifest_icons_and_network_first_service_worker_are_valid(): void
    {
        $manifestPath = public_path('manifest.webmanifest');
        $this->assertFileExists($manifestPath);

        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $this->assertIsArray($manifest);
        $this->assertSame('Laleen Ops', $manifest['name'] ?? null);
        $this->assertSame('Laleen Ops', $manifest['short_name'] ?? null);
        $this->assertSame('standalone', $manifest['display'] ?? null);
        $this->assertSame('#140E0E', $manifest['background_color'] ?? null);
        $this->assertSame('#140E0E', $manifest['theme_color'] ?? null);
        $this->assertSame('/dashboard', $manifest['start_url'] ?? null);

        $icons = collect($manifest['icons'] ?? []);
        $this->assertTrue($icons->contains(fn ($i) => ($i['sizes'] ?? '') === '192x192' && ($i['src'] ?? '') === '/icons/icon-192.png'));
        $this->assertTrue($icons->contains(fn ($i) => ($i['sizes'] ?? '') === '512x512' && ($i['src'] ?? '') === '/icons/icon-512.png'));

        // Verify generated PNG files exist with exact required dimensions
        $expectedDims = [
            public_path('icons/icon-192.png') => [192, 192],
            public_path('icons/icon-512.png') => [512, 512],
            public_path('icons/apple-touch-icon.png') => [180, 180],
        ];
        foreach ($expectedDims as $path => [$w, $h]) {
            $this->assertFileExists($path);
            $info = @getimagesize($path);
            $this->assertIsArray($info, "Invalid PNG icon at {$path}");
            $this->assertSame($w, $info[0]);
            $this->assertSame($h, $info[1]);
        }

        // Verify lightweight network-first Service Worker exists and never caches authenticated navigations
        $swPath = public_path('sw.js');
        $this->assertFileExists($swPath);
        $sw = (string) file_get_contents($swPath);
        $this->assertStringContainsString("request.mode === 'navigate'", $sw);
        $this->assertStringContainsString('fetch(request)', $sw);
        $this->assertStringContainsString("request.method !== 'GET'", $sw);
    }

    public function test_phase_two_mobile_responsive_daily_modules_preserve_desktop_and_render_mobile_views(): void
    {
        $admin = User::factory()->create([
            'name' => 'Afnan Akbar',
            'email' => 'afnan.phase2@laleen.qa',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $manager = User::factory()->create([
            'name' => 'Ahana',
            'email' => 'ahana.phase2@laleen.qa',
            'role' => 'salon_manager',
            'is_active' => true,
        ]);

        $thread = EaManagementThread::create([
            'staff_user_id' => $manager->id,
            'category' => 'pos_audit',
            'title' => 'Old Airport POS Checkout Gap',
            'status' => 'action_required',
            'priority' => 'high',
            'due_at' => Carbon::now('Asia/Qatar')->addHours(2),
            'last_ea_message_at' => Carbon::now('Asia/Qatar')->subMinutes(10),
            'is_test' => false,
        ]);

        EaManagementMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => 'ea',
            'body' => 'Ahana, please close the 1 unpaid checkout gap before Blind EOD Close.',
        ]);

        $customer = Customer::create([
            'name' => 'Noor Al-Mansoor',
            'phone' => '+97455123456',
        ]);

        Lead::create([
            'phone' => '+97455123456',
            'customer_id' => $customer->id,
            'category' => 'inquiry',
            'service_interest' => ['Signature Blowdry'],
            'next_followup_date' => now()->toDateString(),
        ]);

        Appointment::create([
            'customer_name' => 'Noor Al-Mansoor',
            'phone' => '+97455123456',
            'customer_id' => $customer->id,
            'appointment_datetime' => now()->addHours(2),
            'booking_date' => now()->toDateString(),
            'start_time' => '15:00:00',
            'service_name' => 'Signature Blowdry',
            'price' => 250,
            'branch' => 'old_airport',
            'status' => 'confirmed',
        ]);

        // 1. AI Chief of Staff Oversight Master-Detail (List default vs Detail with ?thread=)
        $this->actingAs($admin)
            ->get(route('command-center.index', ['tab' => 'oversight']))
            ->assertOk()
            ->assertSee('id="ovLiveSplit"', false)
            ->assertSee('ov-split is-mobile-list', false)
            ->assertSee('id="ovMobileBackBtn"', false)
            ->assertSee('Back to Inbox', false);

        $this->actingAs($admin)
            ->get(route('command-center.index', ['tab' => 'oversight', 'thread' => $thread->id]))
            ->assertOk()
            ->assertSee('ov-split is-mobile-detail', false)
            ->assertSee('id="ovMobileBackBtn"', false)
            ->assertSee('Old Airport POS Checkout Gap');

        // 2. Dashboard preserves desktop layout and ships scoped 2-col mobile KPI grid CSS
        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('ld-scorecard-grid', false)
            ->assertSee('@media (max-width: 767.98px)', false);

        // 3. Leads renders desktop table intact + mobile card list without wa.me/ links
        $this->actingAs($admin)
            ->get(route('leads.index', ['tab' => 'all']))
            ->assertOk()
            ->assertSee('lm-desktop-table-wrap', false)
            ->assertSee('id="leadsMobileCardList"', false)
            ->assertSee('Noor Al-Mansoor')
            ->assertSee('tel:+97455123456', false)
            ->assertDontSee('wa.me/');

        // 4. Bookings renders desktop table intact + mobile card list with actions
        $this->actingAs($admin)
            ->get(route('appointments.index'))
            ->assertOk()
            ->assertSee('bk-desktop-table-wrap', false)
            ->assertSee('id="bookingsMobileCardList"', false)
            ->assertSee('Noor Al-Mansoor')
            ->assertSee('Signature Blowdry')
            ->assertSee('tel:+97455123456', false);
    }
}
