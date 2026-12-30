<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Customer;
use App\Models\EaManagementMessage;
use App\Models\EaManagementThread;
use App\Models\Expense;
use App\Models\Lead;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Service;
use App\Models\Staff;
use App\Models\StaffComplaint;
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

    public function test_phase_three_mobile_responsive_operational_modules_preserve_desktop_and_render_mobile_views(): void
    {
        $admin = User::factory()->create([
            'name' => 'Afnan Akbar',
            'email' => 'afnan.phase3@laleen.qa',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $manager = User::factory()->create([
            'name' => 'Ahana Manager',
            'email' => 'ahana.phase3@laleen.qa',
            'role' => 'salon_manager',
            'permissions' => ['staff_management' => 'edit', 'operations' => 'edit'],
            'is_active' => true,
        ]);

        $staff = Staff::create([
            'name' => 'Layla Hassan',
            'branch' => 'old_airport',
            'bookable' => true,
        ]);

        $service = Service::create([
            'name' => 'Luxury Keratin',
            'category' => 'Hair',
            'price' => 450,
            'duration' => 90,
        ]);

        $customer = Customer::create([
            'name' => 'Mariam Al-Kuwari',
            'phone' => '+97455987654',
        ]);

        $complaint = StaffComplaint::create([
            'complaint_date' => now()->toDateString(),
            'branch' => 'old_airport',
            'customer_name' => 'Mariam Al-Kuwari',
            'customer_phone' => '+97455987654',
            'service_id' => $service->id,
            'category' => 'Service Quality',
            'description' => 'Blowout did not hold after finishing.',
            'what_happened' => 'Blowout did not hold after finishing.',
        ]);
        $complaint->staffMembers()->sync([$staff->id]);

        Sale::create([
            'customer_id' => $customer->id,
            'staff_id' => $staff->id,
            'created_by' => $admin->id,
            'branch' => 'old_airport',
            'services_total' => 450,
            'products_total' => 0,
            'packages_total' => 0,
            'discount' => 0,
            'tips' => 0,
            'total_amount' => 450,
        ]);

        Expense::create([
            'branch' => 'old_airport',
            'category' => 'Supplies',
            'description' => 'Keratin replenishment bottles',
            'amount' => 180,
            'expense_date' => now()->toDateString(),
            'created_by' => $admin->id,
        ]);

        // 1. Staff Management Directory, Shifts, Org Chart & Complaints (Admin)
        $this->actingAs($admin)
            ->get(route('staffs.index', ['tab' => 'directory']))
            ->assertOk()
            ->assertSee('st-desktop-table-wrap', false)
            ->assertSee('id="staffDirectoryMobileList"', false)
            ->assertSee('Layla Hassan')
            ->assertSee('oc-dept-grid', false)
            ->assertSee('roster-member-col', false);

        $this->actingAs($admin)
            ->get(route('staffs.index', ['tab' => 'complaints']))
            ->assertOk()
            ->assertSee('cmp-desktop-table-wrap', false)
            ->assertSee('id="complaintsMobileCardList"', false)
            ->assertSee('Mariam Al-Kuwari')
            ->assertSee('id="mobile-cmp-resolve-' . $complaint->id . '"', false);

        // Non-admin manager must NOT see the admin-only resolution form on mobile cards
        $this->actingAs($manager)
            ->get(route('staffs.index', ['tab' => 'complaints']))
            ->assertOk()
            ->assertSee('id="complaintsMobileCardList"', false)
            ->assertDontSee('id="mobile-cmp-resolve-' . $complaint->id . '"', false);

        // 2. KPIs Hub — scrollable filter tabs + 2-column compact mobile overview cards
        $this->actingAs($admin)
            ->get(route('kpi.hub'))
            ->assertOk()
            ->assertSee('luxe-filter-controls-row', false)
            ->assertSee('luxe-owner-pills', false)
            ->assertSee('luxe-staff-overview-grid', false)
            ->assertSee('grid-template-columns: repeat(2, minmax(0, 1fr))', false);

        // 3. Enhanced Calendar — quick mobile branch bar + sticky time axis + mobile drawers
        $this->actingAs($admin)
            ->get(route('appointments.calendar'))
            ->assertOk()
            ->assertSee('id="calMobileBranchBar"', false)
            ->assertSee('data-cal-mobile-branch="old_airport"', false)
            ->assertSee('data-cal-mobile-branch="wakrah"', false)
            ->assertSee('cal-time-col', false);

        // 4. Finance — 2-col KPI row + desktop tables preserved + Sales & Expenses mobile cards
        $this->actingAs($admin)
            ->get(route('appointments.revenue.index'))
            ->assertOk()
            ->assertSee('fin-kpi-row', false)
            ->assertSee('fin-desktop-table-wrap', false)
            ->assertSee('id="financeSalesMobileList"', false)
            ->assertSee('id="financeExpensesMobileList"', false)
            ->assertSee('Mariam Al-Kuwari')
            ->assertSee('Keratin replenishment bottles');
    }

    public function test_leads_touch_scroll_tab_bar_and_remaining_sidebar_modules_are_mobile_responsive(): void
    {
        $admin = User::factory()->create([
            'name' => 'Afnan Akbar',
            'email' => 'afnan.phase4@laleen.qa',
            'role' => 'admin',
            'is_active' => true,
        ]);

        Product::create([
            'name' => 'Laleen Hair Elixir Serum',
            'sku' => 'LLN-SER-01',
            'price' => 145,
            'stock_quantity' => 12,
            'low_stock_threshold' => 3,
        ]);

        // 1. Leads tab bar enforces pan-x touch scroll + min-width: 0 + flex: 0 0 auto
        $this->actingAs($admin)
            ->get(route('leads.index'))
            ->assertOk()
            ->assertSee('id="leadQuickFilterBar"', false)
            ->assertSee('touch-action: pan-x;', false)
            ->assertSee('overflow-x: auto !important;', false)
            ->assertSee('flex: 0 0 auto !important;', false)
            ->assertSee('id="overdueLeadsPill"', false)
            ->assertSee('id="bookedLeadsPill"', false);

        // 2. Clients (/clients & /customers)
        $this->actingAs($admin)
            ->get(route('customers.index'))
            ->assertOk()
            ->assertSee('clients-branch-switcher', false)
            ->assertSee('clients-tabs', false)
            ->assertSee('touch-action: pan-x;', false);

        // 3. Services (/services)
        $this->actingAs($admin)
            ->get(route('services.index'))
            ->assertOk()
            ->assertSee('svc-top-tabs', false)
            ->assertSee('svc-cat-rail', false)
            ->assertSee('touch-action: pan-x;', false);

        // 4. Products (/products) — desktop table preserved + mobile product cards
        $this->actingAs($admin)
            ->get(route('products.index'))
            ->assertOk()
            ->assertSee('prod-desktop-table-wrap', false)
            ->assertSee('id="productsMobileCardList"', false)
            ->assertSee('Laleen Hair Elixir Serum')
            ->assertSee('touch-action: pan-x;', false);

        // 5. Stock (/stock) — touch-scroll tabs + sticky item col + responsive table wrapper
        $this->actingAs($admin)
            ->get(route('stock.index'))
            ->assertOk()
            ->assertSee('stk-tabs', false)
            ->assertSee('touch-action: pan-x;', false);

        // 6. AI Chief of Staff — Simulator, Oversight, and Assistant mobile vertical chat scrolling
        $this->actingAs($admin)
            ->get(route('command-center.index', ['tab' => 'oversight', 'view' => 'simulator']))
            ->assertOk()
            ->assertSee('min-height: 360px !important;', false)
            ->assertSee('max-height: 58dvh !important;', false)
            ->assertSee('touch-action: pan-y;', false)
            ->assertSee('overscroll-behavior-y: contain;', false)
            ->assertSee('calc(1.5rem + env(safe-area-inset-bottom, 0px))', false)
            ->assertSee('scrollChatToBottom', false);

        $this->actingAs($admin)
            ->get(route('command-center.index', ['tab' => 'chat']))
            ->assertOk()
            ->assertSee('id="ccMessageThread"', false)
            ->assertSee('touch-action: pan-y;', false)
            ->assertSee('overscroll-behavior-y: contain;', false);
    }
}
