<?php

namespace Tests\Feature;

use App\Http\Controllers\CustomerController;
use App\Models\AdLeadEntry;
use App\Models\Appointment;
use App\Models\AppointmentService;
use App\Models\Customer;
use App\Models\CustomerOutreachLog;
use App\Models\Lead;
use App\Models\Service;
use App\Models\User;
use App\Services\LaleenCommandCenterService;
use App\Support\ClientMaintenancePlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerOutreachLogTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;
    private Service $refillService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = User::factory()->create([
            'name' => 'Ayan Agent',
            'role' => 'admin',
        ]);

        $this->refillService = Service::create([
            'name' => 'Gel Polish Manicure',
            'price' => 160,
            'duration' => 60,
            'rebooking_interval_days' => 21,
            'exclude_from_beauty_planner' => false,
        ]);
    }

    private function createOverdueRefillClient(string $name, string $phone, int $daysAgo = 30): Customer
    {
        $customer = Customer::create([
            'name' => $name,
            'phone' => $phone,
            'branch' => 'old_airport',
        ]);

        $visitAt = now()->subDays($daysAgo)->setTime(12, 0);
        $appt = Appointment::create([
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'phone' => $customer->phone,
            'service_name' => $this->refillService->name,
            'appointment_datetime' => $visitAt,
            'booking_date' => $visitAt->toDateString(),
            'start_time' => '12:00:00',
            'status' => 'completed',
            'branch' => 'old_airport',
            'price' => 160,
        ]);

        AppointmentService::create([
            'appointment_id' => $appt->id,
            'service_id' => $this->refillService->id,
            'name' => $this->refillService->name,
            'price' => 160,
            'original_price' => 160,
            'duration' => 60,
            'start_time' => $visitAt,
        ]);

        return $customer;
    }

    private function createSilentVipClient(string $name, string $phone): Customer
    {
        $customer = Customer::create([
            'name' => $name,
            'phone' => $phone,
            'branch' => 'old_airport',
        ]);

        foreach ([95, 65] as $daysAgo) {
            $visitAt = now()->subDays($daysAgo)->setTime(15, 0);
            Appointment::create([
                'customer_id' => $customer->id,
                'customer_name' => $customer->name,
                'phone' => $customer->phone,
                'service_name' => 'Signature Spa Blowout',
                'appointment_datetime' => $visitAt,
                'booking_date' => $visitAt->toDateString(),
                'start_time' => '15:00:00',
                'status' => 'completed',
                'branch' => 'old_airport',
                'price' => 350,
            ]);
        }

        return $customer;
    }

    public function test_ai_script_preview_never_stamps_cooldown_or_creates_outreach_logs(): void
    {
        config(['services.openai.key' => '', 'services.gemini.key' => '']);
        $customer = $this->createOverdueRefillClient('Sara PreviewOnly', '+97455200001');

        $this->actingAs($this->agent)
            ->postJson(route('customers.ai-retention-script', $customer), [
                'mode' => 'maintenance',
                'language' => 'en',
                'service_name' => 'Gel Polish Manicure',
                'days_overdue' => 9,
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'is_dnd' => false,
                'whatsapp_digits' => '97455200001',
            ]);

        $customer->refresh();
        $this->assertNull($customer->last_retention_contacted_at);
        $this->assertSame(0, CustomerOutreachLog::where('customer_id', $customer->id)->count());
        $this->assertFalse($customer->isOnRetentionCooldown());

        $segments = app(CustomerController::class)->computeRetentionSegments();
        $this->assertContains($customer->id, $segments['due_for_refill']);
    }

    public function test_logging_sent_suppresses_all_retention_queues_without_touching_leads_or_ad_entries(): void
    {
        $refillClient = $this->createOverdueRefillClient('Amna RefillSent', '+97455200002');
        $vipClient = $this->createSilentVipClient('Reem SilentVip', '+97455200003');

        $leadsBefore = Lead::count();
        $adLeadsBefore = AdLeadEntry::count();

        // Confirm both appear before logging
        $segmentsBefore = app(CustomerController::class)->computeRetentionSegments();
        $this->assertContains($refillClient->id, $segmentsBefore['due_for_refill']);
        $this->assertContains($vipClient->id, $segmentsBefore['bleeding_vips']);
        $this->assertTrue((new ClientMaintenancePlanner())->dueQueue()->contains('customer_id', $refillClient->id));

        // Log sent for both clients
        $this->actingAs($this->agent)
            ->postJson(route('customers.outreach-logs.store', $refillClient), [
                'pipeline' => 'beauty_planner',
                'channel' => 'whatsapp',
                'outcome' => 'sent',
                'notes' => 'Sent gel manicure refill reminder',
            ])
            ->assertCreated()
            ->assertJson([
                'success' => true,
                'log' => [
                    'pipeline' => 'beauty_planner',
                    'outcome' => 'sent',
                    'agent_name' => 'Ayan Agent',
                ],
            ]);

        $this->actingAs($this->agent)
            ->postJson(route('customers.outreach-logs.store', $vipClient), [
                'pipeline' => 'silent_client',
                'channel' => 'whatsapp',
                'outcome' => 'sent',
                'notes' => 'VIP win-back WhatsApp sent',
            ])
            ->assertCreated();

        // Strict KPI Guardrail: zero rows created in leads or ad_lead_entries
        $this->assertSame($leadsBefore, Lead::count());
        $this->assertSame($adLeadsBefore, AdLeadEntry::count());

        // Both clients are suppressed across computeRetentionSegments, ClientMaintenancePlanner, and LaleenCommandCenterService
        $segmentsAfter = app(CustomerController::class)->computeRetentionSegments();
        $this->assertNotContains($refillClient->id, $segmentsAfter['due_for_refill']);
        $this->assertNotContains($vipClient->id, $segmentsAfter['bleeding_vips']);
        $this->assertFalse((new ClientMaintenancePlanner())->dueQueue()->contains('customer_id', $refillClient->id));

        $radar = app(LaleenCommandCenterService::class)->read_retention_radar();
        $radarIds = collect($radar['due_for_refill_top'] ?? [])
            ->merge($radar['missing_vips_top'] ?? [])
            ->pluck('customer_id')
            ->all();
        $this->assertNotContains($refillClient->id, $radarIds);
        $this->assertNotContains($vipClient->id, $radarIds);
    }

    public function test_snooze_suppresses_until_expiry_and_resurfaces_afterwards(): void
    {
        $customer = $this->createOverdueRefillClient('Huda Snoozed', '+97455200004');

        $resp = $this->actingAs($this->agent)
            ->postJson(route('customers.outreach-logs.store', $customer), [
                'pipeline' => 'beauty_planner',
                'channel' => 'whatsapp',
                'outcome' => 'snoozed',
                'snooze_days' => 30,
                'notes' => 'Traveling until next month',
            ])
            ->assertCreated()
            ->assertJson(['success' => true]);

        $logId = $resp->json('log.id');
        $customer->refresh();

        $this->assertNotNull($customer->activeSnoozeUntil());
        $this->assertTrue($customer->isOnRetentionCooldown());

        $segmentsWhileSnoozed = app(CustomerController::class)->computeRetentionSegments();
        $this->assertNotContains($customer->id, $segmentsWhileSnoozed['due_for_refill']);
        $this->assertFalse((new ClientMaintenancePlanner())->dueQueue()->contains('customer_id', $customer->id));

        // Fast-forward snooze_until into the past -> client resurfaces cleanly
        CustomerOutreachLog::whereKey($logId)->update([
            'snooze_until' => now()->subDay(),
        ]);

        $customer->refresh();
        $this->assertNull($customer->activeSnoozeUntil());
        $this->assertFalse($customer->isOnRetentionCooldown());

        $segmentsAfterSnooze = app(CustomerController::class)->computeRetentionSegments();
        $this->assertContains($customer->id, $segmentsAfterSnooze['due_for_refill']);
        $this->assertTrue((new ClientMaintenancePlanner())->dueQueue()->contains('customer_id', $customer->id));
    }

    public function test_dnd_permanently_suppresses_blocks_sends_and_clearing_dnd_restores_eligibility(): void
    {
        $customer = $this->createOverdueRefillClient('Mona OptOut', '+97455200005');

        // Mark DND via outreach log endpoint
        $this->actingAs($this->agent)
            ->postJson(route('customers.outreach-logs.store', $customer), [
                'pipeline' => 'beauty_planner',
                'channel' => 'whatsapp',
                'outcome' => 'dnd',
                'notes' => 'Client requested no promotional texts',
            ])
            ->assertCreated()
            ->assertJson([
                'success' => true,
                'customer_state' => [
                    'is_dnd' => true,
                    'dnd_reason' => 'Client requested no promotional texts',
                ],
            ]);

        $customer->refresh();
        $this->assertTrue($customer->isDnd());
        $this->assertSame($this->agent->id, $customer->dnd_by_user_id);

        // Suppressed across retention segments, planner, and radar
        $segmentsDnd = app(CustomerController::class)->computeRetentionSegments();
        $this->assertNotContains($customer->id, $segmentsDnd['due_for_refill']);
        $this->assertFalse((new ClientMaintenancePlanner())->dueQueue()->contains('customer_id', $customer->id));

        // Subsequent attempt to log outcome=sent is rejected with 422
        $this->actingAs($this->agent)
            ->postJson(route('customers.outreach-logs.store', $customer), [
                'pipeline' => 'beauty_planner',
                'channel' => 'whatsapp',
                'outcome' => 'sent',
            ])
            ->assertStatus(422)
            ->assertJson(['success' => false]);

        // Clearing DND via PATCH /customers/{customer}/dnd restores eligibility cleanly
        $this->actingAs($this->agent)
            ->patchJson(route('customers.dnd.toggle', $customer), [
                'dnd' => false,
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'customer_state' => [
                    'is_dnd' => false,
                ],
            ]);

        $customer->refresh();
        $this->assertFalse($customer->isDnd());
        $this->assertNull($customer->dnd_at);
        $this->assertNull($customer->dnd_reason);
        $this->assertFalse($customer->isOnRetentionCooldown());

        $segmentsRestored = app(CustomerController::class)->computeRetentionSegments();
        $this->assertContains($customer->id, $segmentsRestored['due_for_refill']);
        $this->assertTrue((new ClientMaintenancePlanner())->dueQueue()->contains('customer_id', $customer->id));
    }

    public function test_client_360_renders_outreach_history_and_dnd_controls(): void
    {
        $customer = $this->createOverdueRefillClient('Layla ProfileView', '+97455200006');

        CustomerOutreachLog::create([
            'customer_id' => $customer->id,
            'agent_id' => $this->agent->id,
            'pipeline' => 'beauty_planner',
            'channel' => 'whatsapp',
            'outcome' => 'sent',
            'notes' => 'Checked in about Gel Polish Manicure refill',
        ]);

        $this->actingAs($this->agent)
            ->get(route('customers.show', $customer))
            ->assertOk()
            ->assertSee('Outreach history', false)
            ->assertSee('Checked in about Gel Polish Manicure refill')
            ->assertSee('Ayan Agent')
            ->assertSee('Mark DND', false)
            ->assertSee('Open WhatsApp &amp; Log Sent', false)
            ->assertSee('Copy Only', false);
    }
}
