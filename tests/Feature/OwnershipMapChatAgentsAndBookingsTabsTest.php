<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\AppointmentService;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\Staff;
use App\Models\User;
use App\Services\Ea\CrmOperationalBible;
use App\Services\Ea\EaManagementChatService;
use App\Services\Ea\EaRosterAndKpiTelemetryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class OwnershipMapChatAgentsAndBookingsTabsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Staff $oaStylist;
    private Staff $wkStylist;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2026, 12, 18, 12, 0, 0, 'Asia/Qatar'));

        $this->admin = User::factory()->create([
            'name' => 'Afnan Akbar',
            'email' => 'afnan.bk@laleen.qa',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->oaStylist = Staff::create([
            'name' => 'Mariam OA',
            'branch' => 'old_airport',
            'is_remote' => false,
            'bookable' => true,
        ]);

        $this->wkStylist = Staff::create([
            'name' => 'Sara WK',
            'branch' => 'wakrah',
            'is_remote' => false,
            'bookable' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_ownership_map_ui_and_ea_brain_include_areeba_morning_and_zoya_evening_with_privacy_isolation(): void
    {
        $areeba = User::factory()->create([
            'name' => 'Areeba',
            'email' => 'areeba.own@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
        ]);
        $zoya = User::factory()->create([
            'name' => 'Zoya',
            'email' => 'zoya.own@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
        ]);

        // 1. Telemetry single source of truth
        $rosterSvc = app(EaRosterAndKpiTelemetryService::class);
        $map = $rosterSvc->nonKpiOperationalOwnershipMap();

        $this->assertArrayHasKey('chat_agent_morning', $map);
        $this->assertArrayHasKey('chat_agent_evening', $map);
        $this->assertSame(['Areeba'], $map['chat_agent_morning']['owners']);
        $this->assertSame('Chat Agent — Morning Shift', $map['chat_agent_morning']['role_label']);
        $this->assertSame([
            'Collect customer feedback after services.',
            'Follow up with customers through the CRM Leads Module.',
            'Message Social Leads in the CRM.',
        ], $map['chat_agent_morning']['responsibilities']);

        $this->assertSame(['Zoya'], $map['chat_agent_evening']['owners']);
        $this->assertSame('Chat Agent — Evening Shift', $map['chat_agent_evening']['role_label']);
        $this->assertSame([
            'Send appointment reminders to customers.',
            'Follow up with customers who inquire through Meta (Facebook/Instagram) Ads.',
            'Message Social Leads in the CRM.',
        ], $map['chat_agent_evening']['responsibilities']);

        // 2. /kpis Ownership Map tab renders cards for BOTH Areeba (Morning Shift) and Zoya (Evening Shift)
        $hubHtml = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['team' => 'ownership_map']))
            ->assertOk()
            ->getContent();

        $mapStart = strpos($hubHtml, 'id="ownershipMapSection"');
        $this->assertNotFalse($mapStart);
        $mapEnd = strpos($hubHtml, '</section>', $mapStart);
        $this->assertNotFalse($mapEnd);
        $mapSlice = substr($hubHtml, $mapStart, $mapEnd - $mapStart);

        $this->assertStringContainsString('Areeba', $mapSlice);
        $this->assertStringContainsString('Chat Agent — Morning Shift', $mapSlice);
        $this->assertStringContainsString('Collect customer feedback after services.', $mapSlice);
        $this->assertStringContainsString('Follow up with customers through the CRM Leads Module.', $mapSlice);
        $this->assertStringContainsString('Message Social Leads in the CRM.', $mapSlice);

        $this->assertStringContainsString('Zoya', $mapSlice);
        $this->assertStringContainsString('Chat Agent — Evening Shift', $mapSlice);
        $this->assertStringContainsString('Send appointment reminders to customers.', $mapSlice);
        $this->assertStringContainsString('Follow up with customers who inquire through Meta (Facebook/Instagram) Ads.', $mapSlice);

        // 3. CrmOperationalBible injects both across Executive, Voice, MeetStream & Routine prompts
        $bible = app(CrmOperationalBible::class);
        foreach ([$bible->forExecutivePrompt(), $bible->forVoicePrompt(), $bible->meetStreamSystemPrompt()] as $prompt) {
            $this->assertStringContainsString('Areeba (Chat Agent — Morning Shift', $prompt);
            $this->assertStringContainsString('Zoya (Chat Agent — Evening Shift', $prompt);
            $this->assertStringContainsString('Meta (Facebook/Instagram) Ads', $prompt);
            $this->assertStringContainsString('Social Leads in the CRM', $prompt);
        }
        $routine = $bible->forRoutineClassificationPrompt();
        $this->assertStringContainsString('Areeba (AM)', $routine);
        $this->assertStringContainsString('Zoya (PM)', $routine);
        $this->assertLessThan(1200, mb_strlen($routine));

        // 4. Privacy isolation: Areeba's scoped EA telemetry sees ONLY her Morning Shift duties (zero mention of Zoya), and vice versa
        $chatSvc = app(EaManagementChatService::class);
        $areebaJson = json_encode($chatSvc->buildRoleScopedTelemetry($areeba), JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Collect customer feedback after services.', $areebaJson);
        $this->assertStringNotContainsString('Zoya', $areebaJson);
        $this->assertStringNotContainsString('Send appointment reminders', $areebaJson);

        $zoyaJson = json_encode($chatSvc->buildRoleScopedTelemetry($zoya), JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Send appointment reminders to customers.', $zoyaJson);
        $this->assertStringNotContainsString('Areeba', $zoyaJson);
        $this->assertStringNotContainsString('Collect customer feedback', $zoyaJson);
    }

    public function test_bookings_defaults_to_table_tab_renders_analytics_in_dedicated_tab_and_filters_by_service(): void
    {
        $hairCat = ServiceCategory::create(['name' => 'Hair']);
        $nailsCat = ServiceCategory::create(['name' => 'Nails']);

        $svcKeratin = Service::create([
            'name' => 'Keratin Treatment',
            'category_id' => $hairCat->id,
            'price' => 450,
            'duration' => 120,
        ]);
        $svcManicure = Service::create([
            'name' => 'Manicure',
            'category_id' => $nailsCat->id,
            'price' => 90,
            'duration' => 45,
        ]);
        $svcFrenchManicure = Service::create([
            'name' => 'French Manicure',
            'category_id' => $nailsCat->id,
            'price' => 120,
            'duration' => 50,
        ]);
        $svcFacial = Service::create([
            'name' => 'Hydra Facial',
            'category_id' => $hairCat->id,
            'price' => 300,
            'duration' => 60,
        ]);

        // Booking 1: Old Airport — single service Keratin Treatment (relational line)
        $b1 = Appointment::create([
            'customer_name' => 'Nadia Keratin',
            'phone' => '+97455100001',
            'appointment_datetime' => Carbon::create(2026, 12, 18, 11, 0, 0, 'Asia/Qatar'),
            'booking_date' => '2026-12-18',
            'start_time' => '11:00:00',
            'service_name' => 'Keratin Treatment',
            'branch' => 'old_airport',
            'price' => 450,
            'staff_id' => $this->oaStylist->id,
            'status' => 'pending',
        ]);
        AppointmentService::create([
            'appointment_id' => $b1->id,
            'service_id' => $svcKeratin->id,
            'staff_id' => $this->oaStylist->id,
            'name' => $svcKeratin->name,
            'price' => 450,
            'duration' => 120,
            'is_pending' => false,
        ]);

        // Booking 2: Al Wakrah — MULTI-SERVICE booking (Keratin Treatment + Manicure)
        $b2 = Appointment::create([
            'customer_name' => 'Salma Multi',
            'phone' => '+97455100002',
            'appointment_datetime' => Carbon::create(2026, 12, 19, 14, 0, 0, 'Asia/Qatar'),
            'booking_date' => '2026-12-19',
            'start_time' => '14:00:00',
            'service_name' => 'Keratin Treatment, Manicure',
            'branch' => 'wakrah',
            'price' => 540,
            'staff_id' => $this->wkStylist->id,
            'status' => 'completed',
        ]);
        AppointmentService::create([
            'appointment_id' => $b2->id,
            'service_id' => $svcKeratin->id,
            'staff_id' => $this->wkStylist->id,
            'name' => $svcKeratin->name,
            'price' => 450,
            'duration' => 120,
            'is_pending' => false,
        ]);
        AppointmentService::create([
            'appointment_id' => $b2->id,
            'service_id' => $svcManicure->id,
            'staff_id' => $this->wkStylist->id,
            'name' => $svcManicure->name,
            'price' => 90,
            'duration' => 45,
            'is_pending' => false,
        ]);

        // Booking 3: Old Airport — French Manicure ONLY (must NOT falsely match "Manicure")
        $b3 = Appointment::create([
            'customer_name' => 'Reem French',
            'phone' => '+97455100003',
            'appointment_datetime' => Carbon::create(2026, 12, 20, 15, 0, 0, 'Asia/Qatar'),
            'booking_date' => '2026-12-20',
            'start_time' => '15:00:00',
            'service_name' => 'French Manicure',
            'branch' => 'old_airport',
            'price' => 120,
            'staff_id' => $this->oaStylist->id,
            'status' => 'pending',
        ]);
        AppointmentService::create([
            'appointment_id' => $b3->id,
            'service_id' => $svcFrenchManicure->id,
            'staff_id' => $this->oaStylist->id,
            'name' => $svcFrenchManicure->name,
            'price' => 120,
            'duration' => 50,
            'is_pending' => false,
        ]);

        // Booking 4: Old Airport — legacy string-only Hydra Facial (no appointment_service rows)
        Appointment::create([
            'customer_name' => 'Huda Legacy Facial',
            'phone' => '+97455100004',
            'appointment_datetime' => Carbon::create(2026, 12, 21, 16, 0, 0, 'Asia/Qatar'),
            'booking_date' => '2026-12-21',
            'start_time' => '16:00:00',
            'service_name' => 'Blowdry, Hydra Facial',
            'branch' => 'old_airport',
            'price' => 300,
            'staff_id' => $this->oaStylist->id,
            'status' => 'pending',
        ]);

        // 1. Default `/appointments` opens on `Bookings` tab: shows data table + All Services combobox, ZERO analytics cards/charts!
        $defaultResp = $this->actingAs($this->admin)
            ->get(route('appointments.index'))
            ->assertOk()
            ->assertViewHas('activeTab', 'bookings')
            ->assertSee('id="bkTabBookings"', false)
            ->assertSee('id="bkTabAnalytics"', false)
            ->assertSee('Booking Analytics')
            ->assertSee('All Services')
            ->assertSee('id="bkServiceCombobox"', false)
            ->assertSee('Keratin Treatment')
            ->assertSee('Hydra Facial')
            ->assertSee('Nadia Keratin')
            ->assertSee('Salma Multi')
            ->assertSee('Reem French')
            ->assertSee('Huda Legacy Facial')
            ->assertDontSee('Scheduled Pipeline')
            ->assertDontSee('Avg. Booking Value')
            ->assertDontSee('Unique Customers')
            ->assertDontSee('id="bkTrendChart"', false)
            ->assertDontSee('id="bkStatusChart"', false)
            ->assertDontSee('id="bkBranchChart"', false);

        // 2. `Booking Analytics` tab (`?tab=analytics`) renders all KPI summary cards, Trend/Status/Branch charts & branch table, WITHOUT bookings data table
        $this->actingAs($this->admin)
            ->get(route('appointments.index', ['tab' => 'analytics']))
            ->assertOk()
            ->assertViewHas('activeTab', 'analytics')
            ->assertSee('Total Bookings')
            ->assertSee('Scheduled Pipeline')
            ->assertSee('Avg. Booking Value')
            ->assertSee('Unique Customers')
            ->assertSee('Bookings Trend')
            ->assertSee('Status Breakdown')
            ->assertSee('Branch Performance')
            ->assertSee('id="bkTrendChart"', false)
            ->assertSee('id="bkStatusChart"', false)
            ->assertSee('id="bkBranchChart"', false)
            ->assertSee('Old Airport')
            ->assertSee('Al Wakrah')
            ->assertDontSee('class="table bk-table', false)
            ->assertDontSee('id="bkServiceCombobox"', false);

        // 3. Service filter: Keratin Treatment matches BOTH single-service (Nadia) AND multi-service (Salma), excludes Reem & Huda
        $keratinResp = $this->actingAs($this->admin)
            ->get(route('appointments.index', ['service_id' => $svcKeratin->id]))
            ->assertOk()
            ->assertViewHas('serviceId', $svcKeratin->id)
            ->assertSee('Nadia Keratin')
            ->assertSee('Salma Multi')
            ->assertDontSee('Reem French')
            ->assertDontSee('Huda Legacy Facial');
        $this->assertSame(2, $keratinResp->viewData('appointments')->total());

        // 4. Service filter: Manicure matches multi-service Salma ONLY, does NOT falsely match "French Manicure" (Reem)
        $manicureResp = $this->actingAs($this->admin)
            ->get(route('appointments.index', ['service_id' => $svcManicure->id]))
            ->assertOk()
            ->assertSee('Salma Multi')
            ->assertDontSee('Reem French')
            ->assertDontSee('Nadia Keratin');
        $this->assertSame(1, $manicureResp->viewData('appointments')->total());

        // 5. Service filter: Hydra Facial matches legacy comma-separated `appointments.service_name` booking cleanly
        $facialResp = $this->actingAs($this->admin)
            ->get(route('appointments.index', ['service_id' => $svcFacial->id]))
            ->assertOk()
            ->assertSee('Huda Legacy Facial')
            ->assertDontSee('Nadia Keratin');
        $this->assertSame(1, $facialResp->viewData('appointments')->total());

        // 6. Combined filters: Service (Keratin) + Branch (old_airport) + Date Range + Customer Search
        $combinedResp = $this->actingAs($this->admin)
            ->get(route('appointments.index', [
                'period' => 'custom',
                'from' => '2026-12-18',
                'to' => '2026-12-20',
                'branch' => 'old_airport',
                'service_id' => $svcKeratin->id,
                'search' => 'Nadia',
            ]))
            ->assertOk()
            ->assertSee('Nadia Keratin')
            ->assertDontSee('Salma Multi')
            ->assertDontSee('Reem French');
        $this->assertSame(1, $combinedResp->viewData('appointments')->total());

        // Analytics tab respects branch filter cleanly
        $oaAnalytics = $this->actingAs($this->admin)
            ->get(route('appointments.index', ['tab' => 'analytics', 'branch' => 'old_airport']))
            ->assertOk();
        $this->assertSame(3, $oaAnalytics->viewData('totalBookings'));
    }
}
