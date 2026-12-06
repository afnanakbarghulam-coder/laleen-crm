<?php

namespace Tests\Feature;

use App\Http\Controllers\LeadController;
use App\Models\AdLeadEntry;
use App\Models\Appointment;
use App\Models\AppointmentService;
use App\Models\Customer;
use App\Models\KpiMonthlyAd;
use App\Models\Lead;
use App\Models\Service;
use App\Models\Staff;
use App\Models\User;
use App\Services\AdLeadFollowUpSyncService;
use App\Services\LaleenCommandCenterService;
use App\Support\StaffKpiScorecardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Phase1PipelineLeaksAndGuardrailsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $agentZoya;
    private User $agentAreeba;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 11, 20, 12, 0, 0, 'Asia/Qatar'));

        $this->admin = User::factory()->create([
            'name' => 'Admin Owner',
            'email' => 'admin.p1@laleen.qa',
            'role' => 'admin',
            'permissions' => User::defaultPermissionsForRole('admin'),
            'is_active' => true,
        ]);

        $this->agentZoya = User::factory()->create([
            'name' => 'Zoya Ali',
            'email' => 'zoya.p1@laleen.qa',
            'role' => 'agent',
            'permissions' => User::defaultPermissionsForRole('agent'),
            'is_active' => true,
        ]);

        $this->agentAreeba = User::factory()->create([
            'name' => 'Areeba Khan',
            'email' => 'areeba.p1@laleen.qa',
            'role' => 'agent',
            'permissions' => User::defaultPermissionsForRole('agent'),
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_leads_table_has_hot_indexes_and_lost_reason_column(): void
    {
        $this->assertTrue(Schema::hasColumn('leads', 'lost_reason'));
        $this->assertTrue(Schema::hasIndex('leads', 'leads_phone_index'));
        $this->assertTrue(Schema::hasIndex('leads', 'leads_next_followup_date_index'));
        $this->assertTrue(Schema::hasIndex('leads', 'leads_needful_done_index'));
    }

    public function test_phone_normalization_parity_across_customers_leads_bookings_ai_script_and_brief(): void
    {
        // 1. Pre-existing legacy 8-digit Customer must match cleanly on E.164 store without duplicate or unique error
        $legacyCustomer = Customer::create([
            'name' => 'Mariam Legacy',
            'phone' => '55123456',
            'loyalty_points' => 60,
        ]);

        $this->actingAs($this->admin)->post(route('customers.store'), [
            'name' => 'Mariam Al-Kuwari',
            'phone' => '+974 5512-3456',
        ])->assertRedirect();

        $this->assertSame(1, Customer::count());
        $legacyCustomer->refresh();
        $this->assertSame('+97455123456', $legacyCustomer->phone);
        $this->assertSame('Mariam Al-Kuwari', $legacyCustomer->name);

        // 2. Updating another customer to a colliding local variant of '+97455123456' fails validation cleanly
        $otherCustomer = Customer::create([
            'name' => 'Huda Other',
            'phone' => '+97455999888',
        ]);
        $this->actingAs($this->admin)->put(route('customers.update', $otherCustomer), [
            'name' => 'Huda Other',
            'phone' => '5512 3456',
        ])->assertSessionHasErrors('phone');

        // 3. Lead stored with 8-digit phone writes canonical E.164 on leads.phone and links existing E.164 customer
        $this->actingAs($this->admin)->post(route('leads.store'), [
            'country_code' => '974',
            'phone_number' => '5512 3456',
            'customer_name' => 'Mariam Al-Kuwari',
            'category' => 'inquiry',
            'service_interest' => ['Hydra Facial'],
            'next_followup_date' => '2026-11-21',
        ])->assertRedirect();

        $lead = Lead::firstOrFail();
        $this->assertSame('+97455123456', $lead->phone);
        $this->assertSame($legacyCustomer->id, $lead->customer_id);
        $this->assertSame(2, Customer::count());

        // 4. Legacy 8-digit lead without customer_id resolves E.164 customer name in Morning Money Brief & AI Script
        $legacyUnlinkedLead = Lead::create([
            'phone' => '55123456',
            'customer_id' => null,
            'category' => 'inquiry',
            'service_interest' => ['Hydra Facial'],
            'next_followup_date' => '2026-11-20',
            'needful_done' => null,
        ]);

        // Add a completed appointment stored with bare 8-digit phone so history lookup tests cross-format match
        $service = Service::create(['name' => 'Hydra Facial', 'price' => 300, 'duration' => 60]);
        $staff = Staff::create([
            'name' => 'Lina Stylist',
            'branch' => 'old_airport',
            'availability_status' => 'present',
            'bookable' => true,
        ]);
        $staff->services()->attach($service->id);

        Appointment::create([
            'customer_id' => null,
            'customer_name' => 'Mariam Al-Kuwari',
            'phone' => '55123456',
            'service_name' => 'Hydra Facial',
            'appointment_datetime' => '2026-11-10 14:00:00',
            'booking_date' => '2026-11-10',
            'start_time' => '14:00:00',
            'branch' => 'old_airport',
            'staff_id' => $staff->id,
            'price' => 300,
            'status' => 'completed',
        ]);

        $brief = app(LeadController::class)->buildMorningMoneyBrief();
        $briefItem = collect($brief['top_money_leads'])->firstWhere('id', $legacyUnlinkedLead->id);
        $this->assertNotNull($briefItem);
        $this->assertSame('Mariam Al-Kuwari', $briefItem['name']);

        config(['services.openai.key' => null, 'services.gemini.key' => null]);
        $aiResp = $this->actingAs($this->admin)
            ->postJson(route('leads.ai-script', $legacyUnlinkedLead))
            ->assertOk();
        $this->assertStringContainsString('Mariam Al-Kuwari', (string) $aiResp->json('script'));

        // 5. Booking with 8-digit phone auto-closes BOTH E.164 and legacy 8-digit open leads without leaving follow-ups open
        $this->actingAs($this->admin)->post(route('appointments.store'), [
            'booking_agent_id' => 'salon_staff',
            'customer_name' => 'Mariam Al-Kuwari',
            'phone' => '55123456',
            'appointment_datetime' => '2026-11-22 15:00:00',
            'service_name' => ['Hydra Facial'],
            'branch' => 'old_airport',
            'staff_id' => $staff->id,
            'price' => 300,
        ])->assertRedirect();

        $this->assertSame(0, Lead::open()->count(), 'All open leads across E.164 and 8-digit formats must auto-close on booking');
        $this->assertSame(2, Customer::count(), 'No duplicate customer should be created for +97455123456 vs 55123456');

        // 6. Command Center unrecovered cancellations recognizes cross-format rebooking (+974 vs 8-digit)
        $cancelledCust = Customer::create(['name' => 'Reem Cancel', 'phone' => '+97466778899']);
        Appointment::create([
            'customer_id' => null,
            'customer_name' => 'Reem Cancel',
            'phone' => '+97466778899',
            'service_name' => 'Hydra Facial',
            'appointment_datetime' => '2026-11-18 11:00:00',
            'booking_date' => '2026-11-18',
            'branch' => 'old_airport',
            'price' => 300,
            'status' => 'cancelled',
        ]);
        Appointment::create([
            'customer_id' => $cancelledCust->id,
            'customer_name' => 'Reem Cancel',
            'phone' => '66778899',
            'service_name' => 'Hydra Facial',
            'appointment_datetime' => '2026-11-21 11:00:00',
            'booking_date' => '2026-11-21',
            'branch' => 'old_airport',
            'price' => 300,
            'status' => 'pending',
        ]);

        $unrec = app(LaleenCommandCenterService::class)->read_unrecovered_cancellations(14);
        $this->assertSame(0, $unrec['unrecovered_count']);
    }

    public function test_unassigned_cancellations_surface_to_chat_agents_single_slice_reschedule_restores_pending_and_disqualified_stays_untouched(): void
    {
        $todayStr = Lead::salonToday()->toDateString();

        // 1. Unassigned cancel & no_show leads MUST surface in Zoya's pendingFollowUpsQuery
        $unassignedCancel = Lead::create([
            'phone' => '+97455010101',
            'assigned_agent_id' => null,
            'category' => 'cancel',
            'categories' => ['cancel'],
            'next_followup_date' => $todayStr,
            'needful_done' => null,
        ]);
        $unassignedNoShow = Lead::create([
            'phone' => '+97455020202',
            'assigned_agent_id' => null,
            'category' => 'no_show',
            'categories' => ['no_show'],
            'next_followup_date' => $todayStr,
            'needful_done' => null,
        ]);
        // Unassigned regular inquiry & another agent's assigned lead must stay excluded from Zoya's personal bell
        $unassignedInquiry = Lead::create([
            'phone' => '+97455030303',
            'assigned_agent_id' => null,
            'category' => 'inquiry',
            'categories' => ['inquiry'],
            'next_followup_date' => $todayStr,
            'needful_done' => null,
        ]);
        $areebaAssigned = Lead::create([
            'phone' => '+97455040404',
            'assigned_agent_id' => $this->agentAreeba->id,
            'category' => 'cancel',
            'categories' => ['cancel'],
            'next_followup_date' => $todayStr,
            'needful_done' => null,
        ]);
        $zoyaAssigned = Lead::create([
            'phone' => '+97455050505',
            'assigned_agent_id' => $this->agentZoya->id,
            'category' => 'inquiry',
            'categories' => ['inquiry'],
            'next_followup_date' => $todayStr,
            'needful_done' => null,
        ]);

        $zoyaPendingIds = Lead::pendingFollowUpsQuery($this->agentZoya)->pluck('id')->all();
        $this->assertContains($unassignedCancel->id, $zoyaPendingIds);
        $this->assertContains($unassignedNoShow->id, $zoyaPendingIds);
        $this->assertContains($zoyaAssigned->id, $zoyaPendingIds);
        $this->assertNotContains($unassignedInquiry->id, $zoyaPendingIds);
        $this->assertNotContains($areebaAssigned->id, $zoyaPendingIds);

        // 2. Single-slice reschedule on a cancelled multi-slice appointment resets status to pending & closes win-back lead
        $svc1 = Service::create(['name' => 'Blowdry', 'price' => 150, 'duration' => 45]);
        $svc2 = Service::create(['name' => 'Manicure', 'price' => 120, 'duration' => 45]);
        $staff = Staff::create([
            'name' => 'Nora Stylist',
            'branch' => 'old_airport',
            'availability_status' => 'present',
            'bookable' => true,
        ]);
        $staff->services()->attach([$svc1->id, $svc2->id]);

        $cust = Customer::create(['name' => 'Amna Multi', 'phone' => '+97455060606']);
        $appt = Appointment::create([
            'customer_id' => $cust->id,
            'customer_name' => 'Amna Multi',
            'phone' => '+97455060606',
            'service_name' => 'Blowdry, Manicure',
            'appointment_datetime' => '2026-11-23 11:00:00',
            'booking_date' => '2026-11-23',
            'start_time' => '11:00:00',
            'branch' => 'old_airport',
            'staff_id' => $staff->id,
            'price' => 270,
            'status' => 'cancelled',
        ]);
        $line1 = AppointmentService::create([
            'appointment_id' => $appt->id,
            'service_id' => $svc1->id,
            'name' => 'Blowdry',
            'price' => 150,
            'final_price' => 150,
            'duration' => 45,
            'staff_id' => $staff->id,
            'start_time' => '2026-11-23 11:00:00',
            'sort_order' => 0,
            'is_pending' => false,
        ]);
        AppointmentService::create([
            'appointment_id' => $appt->id,
            'service_id' => $svc2->id,
            'name' => 'Manicure',
            'price' => 120,
            'final_price' => 120,
            'duration' => 45,
            'staff_id' => $staff->id,
            'start_time' => '2026-11-23 11:45:00',
            'sort_order' => 1,
            'is_pending' => false,
        ]);

        $winBackLead = Lead::create([
            'phone' => '+97455060606',
            'customer_id' => $cust->id,
            'category' => 'cancel',
            'categories' => ['cancel'],
            'service_interest' => ['Blowdry', 'Manicure'],
            'next_followup_date' => $todayStr,
            'needful_done' => null,
        ]);

        $this->actingAs($this->admin)
            ->patchJson(route('appointments.reschedule', $appt), [
                'appointment_service_id' => $line1->id,
                'appointment_datetime' => '2026-11-24 13:00:00',
                'staff_id' => $staff->id,
                'branch' => 'old_airport',
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertSame('pending', $appt->fresh()->status);
        $winBackLead->refresh();
        $this->assertSame('booked', $winBackLead->needful_done);
        $this->assertSame($appt->id, $winBackLead->appointment_id);
        $this->assertNull($winBackLead->next_followup_date);

        // 3. Disqualified leads are NEVER touched or reopened by autoCloseOpenLeadsForBooking()
        $disqCust = Customer::create(['name' => 'Spam Client', 'phone' => '+97455070707']);
        $disqLead = Lead::create([
            'phone' => '+97455070707',
            'customer_id' => $disqCust->id,
            'category' => 'inquiry',
            'service_interest' => ['Blowdry'],
            'needful_done' => 'disqualified',
            'disqualification_reason' => 'Spam / Fake',
            'next_followup_date' => null,
        ]);

        $this->actingAs($this->admin)->post(route('appointments.store'), [
            'booking_agent_id' => 'salon_staff',
            'customer_name' => 'Spam Client',
            'phone' => '+97455070707',
            'appointment_datetime' => '2026-11-25 14:00:00',
            'service_name' => ['Blowdry'],
            'branch' => 'old_airport',
            'staff_id' => $staff->id,
            'price' => 150,
        ])->assertRedirect();

        $disqLead->refresh();
        $this->assertSame('disqualified', $disqLead->needful_done);
        $this->assertSame('Spam / Fake', $disqLead->disqualification_reason);
        $this->assertNull($disqLead->appointment_id);

        // 4. Bookings Reschedule modal defaults cancelled/no_show status to pending in UI script
        $bookingsHtml = $this->actingAs($this->admin)->get(route('appointments.index'))->assertOk()->getContent();
        $this->assertStringContainsString('id="editStatusRestoreHint"', $bookingsHtml);
        $this->assertStringContainsString("isWinBackRestore ? 'pending' : appt.status", $bookingsHtml);
    }

    public function test_category_priority_ranks_cancel_above_follow_up(): void
    {
        $this->assertSame(['no_show', 'cancel', 'follow_up', 'combos_packages', 'inquiry'], Lead::CATEGORY_PRIORITY);
        $this->assertSame('cancel', Lead::resolvePrimaryCategory(['follow_up', 'cancel']));
        $this->assertSame('no_show', Lead::resolvePrimaryCategory(['cancel', 'no_show', 'follow_up']));

        $lead = Lead::create([
            'phone' => '+97455110011',
            'categories' => ['follow_up', 'cancel'],
            'next_followup_date' => '2026-11-21',
        ]);
        $this->assertSame('cancel', $lead->category);
    }

    public function test_organic_social_source_is_preserved_on_merges_and_retention_sync_protects_contacted_ad_and_winback_leads(): void
    {
        // 1. Existing organic_instagram lead MUST keep source='organic_instagram' when merged via + Add Lead
        $organicLead = Lead::create([
            'phone' => '+97455220022',
            'source' => 'organic_instagram',
            'inbound_qualification_status' => Lead::INBOUND_QUAL_PENDING,
            'service_interest' => ['Hydra Facial'],
            'next_followup_date' => '2026-11-20',
            'needful_done' => null,
        ]);

        $this->actingAs($this->admin)->post(route('leads.store'), [
            'country_code' => '974',
            'phone_number' => '55220022',
            'customer_name' => 'Salma IG',
            'category' => 'follow_up',
            'source' => 'WhatsApp',
            'service_interest' => ['Blowdry'],
            'next_followup_date' => '2026-11-22',
        ])->assertRedirect();

        $organicLead->refresh();
        $this->assertSame('organic_instagram', $organicLead->source);

        // 2. Paid Ad sync onto the same open organic_instagram lead MUST NOT overwrite source='organic_instagram'
        $adEntry = AdLeadEntry::create([
            'date' => '2026-11-20',
            'customer_name' => 'Salma IG',
            'phone' => '55220022',
            'category' => 'Facial Ads',
            'status' => 'follow_up',
            'follow_up_date' => '2026-11-22',
        ]);
        AdLeadFollowUpSyncService::syncFromAdLead($adEntry, '2026-11-22', null, true);
        $organicLead->refresh();
        $this->assertSame('organic_instagram', $organicLead->source);

        // 3. Retention sync skips already-Contacted, Paid-Ad-linked, and Cancel/No-Show open leads
        $service = Service::create(['name' => 'Keratin', 'price' => 600, 'duration' => 120, 'rebooking_interval_days' => 20]);
        $staff = Staff::create(['name' => 'Maya', 'branch' => 'old_airport', 'availability_status' => 'present', 'bookable' => true]);

        // Helper to seed an overdue refill customer (completed 35 days ago, > 20d interval)
        $makeOverdueClient = function (string $name, string $phone) use ($service, $staff): Customer {
            $c = Customer::create(['name' => $name, 'phone' => $phone, 'branch' => 'old_airport']);
            $a = Appointment::create([
                'customer_id' => $c->id,
                'customer_name' => $name,
                'phone' => $phone,
                'service_name' => $service->name,
                'appointment_datetime' => '2026-10-15 12:00:00',
                'booking_date' => '2026-10-15',
                'branch' => 'old_airport',
                'staff_id' => $staff->id,
                'price' => 600,
                'status' => 'completed',
            ]);
            AppointmentService::create([
                'appointment_id' => $a->id,
                'service_id' => $service->id,
                'name' => $service->name,
                'price' => 600,
                'final_price' => 600,
                'duration' => 120,
                'staff_id' => $staff->id,
                'start_time' => '2026-10-15 12:00:00',
                'sort_order' => 0,
                'is_pending' => false,
            ]);

            return $c;
        };

        $contactedCust = $makeOverdueClient('Contacted Client', '+97455330011');
        $contactedLead = Lead::create([
            'phone' => '+97455330011',
            'customer_id' => $contactedCust->id,
            'category' => 'follow_up',
            'needful_done' => 'yes',
            'next_followup_date' => '2026-11-28',
            'customer_remarks' => 'Already chatting on WhatsApp',
        ]);

        $adCust = $makeOverdueClient('Active Ad Client', '+97455330022');
        $linkedAd = AdLeadEntry::create([
            'date' => '2026-11-19',
            'customer_id' => $adCust->id,
            'customer_name' => 'Active Ad Client',
            'phone' => '55330022',
            'category' => 'Keratin Ads',
            'status' => 'will_let_you_know',
            'follow_up_date' => '2026-11-25',
            'remarks' => 'Asking husband tonight',
        ]);
        $adLinkedLead = Lead::create([
            'phone' => '+97455330022',
            'customer_id' => $adCust->id,
            'ad_lead_id' => $linkedAd->id,
            'category' => 'follow_up',
            'source' => 'Paid Ads · Keratin Ads',
            'needful_done' => null,
            'next_followup_date' => '2026-11-25',
            'customer_remarks' => 'Asking husband tonight',
        ]);
        $linkedAd->update(['lead_id' => $adLinkedLead->id]);

        $cancelCust = $makeOverdueClient('Cancel Winback Client', '+97455330033');
        $cancelLead = Lead::create([
            'phone' => '+97455330033',
            'customer_id' => $cancelCust->id,
            'category' => 'cancel',
            'categories' => ['cancel'],
            'needful_done' => null,
            'next_followup_date' => '2026-11-24',
            'customer_remarks' => 'Rescheduling next week',
        ]);

        $cleanCust = $makeOverdueClient('Clean Retention Client', '+97455330044');

        // Bulk sync-retention-leads is retired (410 Gone); explicit promote-to-lead protects existing contacted, Paid Ad, and Cancel leads
        $this->actingAs($this->admin)
            ->postJson(route('customers.sync-retention-leads'))
            ->assertStatus(410);

        $this->actingAs($this->admin)
            ->postJson(route('customers.promote-to-lead', $contactedCust), ['pipeline' => 'beauty_planner'])
            ->assertOk()
            ->assertJsonPath('existed', true);
        $this->actingAs($this->admin)
            ->postJson(route('customers.promote-to-lead', $adCust), ['pipeline' => 'beauty_planner'])
            ->assertOk()
            ->assertJsonPath('existed', true);
        $this->actingAs($this->admin)
            ->postJson(route('customers.promote-to-lead', $cancelCust), ['pipeline' => 'beauty_planner'])
            ->assertOk()
            ->assertJsonPath('existed', true);
        $this->actingAs($this->admin)
            ->postJson(route('customers.promote-to-lead', $cleanCust), [
                'pipeline' => 'beauty_planner',
                'notes' => 'Client replied for Keratin refresh',
            ])
            ->assertCreated()
            ->assertJsonPath('existed', false);

        // Contacted lead untouched
        $contactedLead->refresh();
        $this->assertSame('yes', $contactedLead->needful_done);
        $this->assertSame('2026-11-28', $contactedLead->next_followup_date->toDateString());
        $this->assertSame('Already chatting on WhatsApp', $contactedLead->customer_remarks);

        // Paid Ad lead untouched & no reverse sync overwrite on ad_lead_entries
        $adLinkedLead->refresh();
        $linkedAd->refresh();
        $this->assertSame($linkedAd->id, $adLinkedLead->ad_lead_id);
        $this->assertSame('2026-11-25', $adLinkedLead->next_followup_date->toDateString());
        $this->assertSame('Asking husband tonight', $adLinkedLead->customer_remarks);
        $this->assertSame('Asking husband tonight', $linkedAd->remarks);
        $this->assertSame('will_let_you_know', $linkedAd->status);

        // Cancel win-back lead untouched
        $cancelLead->refresh();
        $this->assertSame('2026-11-24', $cancelLead->next_followup_date->toDateString());
        $this->assertSame('Rescheduling next week', $cancelLead->customer_remarks);

        // Clean retention client DID get a canonical E.164 follow-up lead
        $newRetentionLead = Lead::where('customer_id', $cleanCust->id)->first();
        $this->assertNotNull($newRetentionLead);
        $this->assertSame('+97455330044', $newRetentionLead->phone);
        $this->assertStringContainsString('Client replied for Keratin refresh', (string) $newRetentionLead->customer_remarks);
    }

    public function test_staff_kpi_scorecard_service_reads_monthly_ads_table_accurately_for_ayan(): void
    {
        KpiMonthlyAd::create([
            'ad_name' => 'Keratin Nov Scale',
            'person_responsible' => 'Ayan',
            'offer' => 'Keratin 399',
            'plan_month' => '2026-11',
            'target_branch' => 'Old Airport',
            'phase' => 'Scaling',
            'total_budget' => 1200,
        ]);
        KpiMonthlyAd::create([
            'ad_name' => 'Nails Nov Test 1',
            'person_responsible' => 'Ayan',
            'offer' => 'Gel 99',
            'plan_month' => '2026-11',
            'target_branch' => 'Wakrah',
            'phase' => 'Testing',
            'total_budget' => 500,
        ]);
        KpiMonthlyAd::create([
            'ad_name' => 'Facial Nov Test 2',
            'person_responsible' => 'Ayan',
            'offer' => 'Facial 199',
            'plan_month' => '2026-11',
            'target_branch' => 'All Branches',
            'phase' => 'Testing',
            'total_budget' => 400,
        ]);
        KpiMonthlyAd::create([
            'ad_name' => 'Dec Future Ad',
            'person_responsible' => 'Ayan',
            'offer' => 'Dec Offer',
            'plan_month' => '2026-12',
            'target_branch' => 'Old Airport',
            'phase' => 'Scaling',
            'total_budget' => 800,
        ]);

        $monthStart = Carbon::create(2026, 11, 1, 0, 0, 0, 'Asia/Qatar');
        $monthEnd = Carbon::create(2026, 11, 30, 23, 59, 59, 'Asia/Qatar');
        $scorecards = app(StaffKpiScorecardService::class)->buildExecutiveScorecard('2026-11', $monthStart, $monthEnd, true);
        $ayan = $scorecards['ayan'];

        $this->assertSame(3, $ayan['monthly_ads_total']);
        $this->assertSame(1, $ayan['scaling_ads_count']);
        $this->assertSame(2, $ayan['testing_ads_count']);
    }

    public function test_lost_reason_and_disqualification_reason_capture_validation_and_leads_display(): void
    {
        $customer = Customer::create(['name' => 'Nadia Lost', 'phone' => '+97455440044']);
        $lead = Lead::create([
            'phone' => '+97455440044',
            'customer_id' => $customer->id,
            'category' => 'inquiry',
            'service_interest' => ['Hydra Facial'],
            'next_followup_date' => '2026-11-20',
            'needful_done' => null,
        ]);

        // 1. Transitioning to Lost ('no') without lost_reason fails validation (422)
        $this->actingAs($this->admin)
            ->patchJson(route('leads.needful-done', $lead), ['needful_done' => 'no'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['lost_reason']);

        // 2. Saving Lost ('no') with canonical lost_reason persists cleanly and displays in /leads
        $this->actingAs($this->admin)
            ->patchJson(route('leads.needful-done', $lead), [
                'needful_done' => 'no',
                'lost_reason' => 'Too expensive',
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'lost_reason' => 'Too expensive',
            ]);

        $lead->refresh();
        $this->assertSame('no', $lead->needful_done);
        $this->assertSame('Too expensive', $lead->lost_reason);
        $this->assertNull($lead->next_followup_date);

        $this->actingAs($this->admin)
            ->get(route('leads.index', ['tab' => 'all']))
            ->assertOk()
            ->assertSee('Lost: Too expensive');

        // 3. Selecting 'Other' + optional short note formats cleanly as 'Other: ...'
        $this->actingAs($this->admin)
            ->patchJson(route('leads.needful-done', $lead), [
                'needful_done' => 'no',
                'lost_reason' => 'Other',
                'lost_reason_note' => 'Traveling abroad until Jan',
            ])
            ->assertOk()
            ->assertJsonPath('lost_reason', 'Other: Traveling abroad until Jan');

        // 4. Marking Disqualified captures disqualification_reason and clears lost_reason
        $this->actingAs($this->admin)
            ->patchJson(route('leads.needful-done', $lead), [
                'needful_done' => 'disqualified',
                'disqualification_reason' => 'Spam / Fake',
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'lost_reason' => null,
                'disqualification_reason' => 'Spam / Fake',
            ]);

        $this->actingAs($this->admin)
            ->get(route('leads.index', ['tab' => 'all']))
            ->assertOk()
            ->assertSee('Disqualified: Spam / Fake');

        // 5. Reopening to Contacted ('yes') clears both reasons cleanly
        $this->actingAs($this->admin)
            ->patchJson(route('leads.needful-done', $lead), ['needful_done' => 'yes'])
            ->assertOk();
        $lead->refresh();
        $this->assertNull($lead->lost_reason);
        $this->assertNull($lead->disqualification_reason);
    }
}
