<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\AppointmentService;
use App\Models\ClientFreebieCredit;
use App\Models\ClientPackage;
use App\Models\ClientPackageService;
use App\Models\Combo;
use App\Models\Customer;
use App\Models\Service;
use App\Models\ServiceFreebiePackage;
use App\Models\Staff;
use App\Models\StaffComplaint;
use App\Models\StaffDeduction;
use App\Models\StaffNotice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BookingsCatalogFilterAndComplaintsUpgradeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Staff $oaStylist;
    private Staff $oaAssistant;
    private Staff $wkStylist;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2026, 12, 18, 13, 0, 0, 'Asia/Qatar'));

        $this->admin = User::factory()->create([
            'name' => 'Afnan Akbar',
            'email' => 'afnan.upgrade@laleen.qa',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->oaStylist = Staff::create([
            'name' => 'Nadia OA',
            'first_name' => 'Nadia',
            'branch' => 'old_airport',
            'is_remote' => false,
            'bookable' => true,
        ]);

        $this->oaAssistant = Staff::create([
            'name' => 'Lina OA',
            'first_name' => 'Lina',
            'branch' => 'old_airport',
            'is_remote' => false,
            'bookable' => true,
        ]);

        $this->wkStylist = Staff::create([
            'name' => 'Sara WK',
            'first_name' => 'Sara',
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

    public function test_bookings_all_services_filter_includes_and_filters_individual_services_combos_and_freebies(): void
    {
        $keratin = Service::create(['name' => 'Signature Keratin', 'category' => 'Hair', 'price' => 350, 'duration' => 120]);
        $manicure = Service::create(['name' => 'Classic Manicure', 'category' => 'Nails', 'price' => 80, 'duration' => 45]);
        $threading = Service::create(['name' => 'Eyebrow Threading', 'category' => 'Brows', 'price' => 40, 'duration' => 15]);

        $combo = Combo::create([
            'name' => '5-Services Glow Offer',
            'price' => 199,
            'quantity_included' => 5,
            'validity_days' => 7,
            'default_duration' => 90,
            'status' => 'active',
        ]);

        $freebiePkg = ServiceFreebiePackage::create([
            'name' => 'Keratin + 2 Freebies',
            'anchor_service_id' => $keratin->id,
            'price' => 399,
            'free_choices_count' => 2,
            'validity_days' => 7,
            'is_active' => true,
        ]);

        // 1. Individual Service booking
        $indivAppt = Appointment::create([
            'branch' => 'old_airport',
            'customer_name' => 'Huda Individual',
            'phone' => '55001111',
            'staff_id' => $this->oaStylist->id,
            'service_name' => 'Classic Manicure',
            'appointment_datetime' => '2026-12-18 11:00:00',
            'duration' => 45,
            'price' => 80,
            'status' => 'confirmed',
        ]);
        AppointmentService::create([
            'appointment_id' => $indivAppt->id,
            'service_id' => $manicure->id,
            'staff_id' => $this->oaStylist->id,
            'sort_order' => 0,
            'name' => 'Classic Manicure',
            'price' => 80,
            'duration' => 45,
        ]);

        // 2. Combo Offer booking (Al Wakrah)
        $comboAppt = Appointment::create([
            'branch' => 'wakrah',
            'customer_name' => 'Noor Combo',
            'phone' => '55002222',
            'staff_id' => $this->wkStylist->id,
            'combo_id' => $combo->id,
            'combo_name' => $combo->name,
            'service_name' => '5-Services Glow Offer',
            'appointment_datetime' => '2026-12-18 14:00:00',
            'duration' => 90,
            'price' => 199,
            'status' => 'confirmed',
        ]);
        AppointmentService::create([
            'appointment_id' => $comboAppt->id,
            'service_id' => $manicure->id,
            'combo_id' => $combo->id,
            'combo_name' => $combo->name,
            'staff_id' => $this->wkStylist->id,
            'sort_order' => 0,
            'name' => 'Classic Manicure',
            'price' => 0,
            'duration' => 45,
        ]);

        // 3. Service + Freebies booking (Old Airport)
        $freebieCustomer = Customer::create([
            'name' => 'Maha Freebie',
            'phone' => '55003333',
            'branch' => 'old_airport',
        ]);
        $freebieAppt = Appointment::create([
            'branch' => 'old_airport',
            'customer_id' => $freebieCustomer->id,
            'customer_name' => 'Maha Freebie',
            'phone' => '55003333',
            'staff_id' => $this->oaStylist->id,
            'freebie_package_id' => $freebiePkg->id,
            'service_name' => 'Signature Keratin, Eyebrow Threading',
            'appointment_datetime' => '2026-12-18 16:00:00',
            'duration' => 135,
            'price' => 399,
            'status' => 'confirmed',
        ]);
        AppointmentService::create([
            'appointment_id' => $freebieAppt->id,
            'service_id' => $keratin->id,
            'freebie_package_id' => $freebiePkg->id,
            'is_freebie_redemption' => false,
            'staff_id' => $this->oaStylist->id,
            'sort_order' => 0,
            'name' => 'Signature Keratin',
            'price' => 399,
            'duration' => 120,
        ]);
        AppointmentService::create([
            'appointment_id' => $freebieAppt->id,
            'service_id' => $threading->id,
            'freebie_package_id' => $freebiePkg->id,
            'is_freebie_redemption' => true,
            'staff_id' => $this->oaStylist->id,
            'sort_order' => 1,
            'name' => 'Eyebrow Threading',
            'price' => 0,
            'duration' => 15,
        ]);

        // Default Bookings tab renders all 3 catalog groups inside #bkServiceCombobox
        $indexHtml = $this->actingAs($this->admin)
            ->get(route('appointments.index', ['period' => 'this_month']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('id="bkServiceCombobox"', $indexHtml);
        $this->assertStringContainsString('Individual Services', $indexHtml);
        $this->assertStringContainsString('Combo Offers', $indexHtml);
        $this->assertStringContainsString('Services + Freebies', $indexHtml);
        $this->assertStringContainsString('data-filter-value="service:' . $keratin->id . '"', $indexHtml);
        $this->assertStringContainsString('data-filter-value="combo:' . $combo->id . '"', $indexHtml);
        $this->assertStringContainsString('data-filter-value="freebie:' . $freebiePkg->id . '"', $indexHtml);

        // Filter by Combo Offer
        $comboRes = $this->actingAs($this->admin)
            ->get(route('appointments.index', [
                'period' => 'this_month',
                'service_filter' => 'combo:' . $combo->id,
            ]))
            ->assertOk();

        $comboRes->assertSee('Noor Combo');
        $comboRes->assertDontSee('Huda Individual');
        $comboRes->assertDontSee('Maha Freebie');

        // Filter by Service + Freebies package
        $freebieRes = $this->actingAs($this->admin)
            ->get(route('appointments.index', [
                'period' => 'this_month',
                'service_filter' => 'freebie:' . $freebiePkg->id,
            ]))
            ->assertOk();

        $freebieRes->assertSee('Maha Freebie');
        $freebieRes->assertDontSee('Huda Individual');
        $freebieRes->assertDontSee('Noor Combo');

        // Filter by Individual Service + Branch + Customer Search combined
        $combinedRes = $this->actingAs($this->admin)
            ->get(route('appointments.index', [
                'period' => 'this_month',
                'branch' => 'old_airport',
                'service_filter' => 'service:' . $manicure->id,
                'search' => 'Huda',
            ]))
            ->assertOk();

        $combinedRes->assertSee('Huda Individual');
        $combinedRes->assertDontSee('Noor Combo');
        $combinedRes->assertDontSee('Maha Freebie');

        // Backward-compatible legacy ?service_id= parameter still works
        $legacyRes = $this->actingAs($this->admin)
            ->get(route('appointments.index', [
                'period' => 'this_month',
                'service_id' => $keratin->id,
            ]))
            ->assertOk();

        $legacyRes->assertSee('Maha Freebie');
        $legacyRes->assertDontSee('Huda Individual');
    }

    public function test_complaints_date_scoped_auto_pull_breaks_down_combo_services_and_separate_freebies(): void
    {
        $haircut = Service::create(['name' => 'Luxury Haircut', 'category' => 'Hair', 'price' => 120, 'duration' => 45]);
        $blowdry = Service::create(['name' => 'Silk Blowdry', 'category' => 'Hair', 'price' => 90, 'duration' => 45]);
        $manicure = Service::create(['name' => 'Gel Manicure', 'category' => 'Nails', 'price' => 110, 'duration' => 45]);
        $pedicure = Service::create(['name' => 'Spa Pedicure', 'category' => 'Nails', 'price' => 130, 'duration' => 60]);
        $facial = Service::create(['name' => 'Hydra Facial', 'category' => 'Skin', 'price' => 250, 'duration' => 60]);
        $freebieSvc = Service::create(['name' => 'Eyebrow Threading', 'category' => 'Brows', 'price' => 40, 'duration' => 15]);
        $olderSvc = Service::create(['name' => 'Hair Oil Bath', 'category' => 'Hair', 'price' => 150, 'duration' => 45]);

        $combo = Combo::create([
            'name' => '5-Services Offer',
            'price' => 199,
            'quantity_included' => 5,
            'validity_days' => 7,
            'default_duration' => 180,
            'status' => 'active',
        ]);

        $freebiePkg = ServiceFreebiePackage::create([
            'name' => 'Hydra Facial + 1 Freebie',
            'anchor_service_id' => $facial->id,
            'price' => 250,
            'free_choices_count' => 1,
            'validity_days' => 7,
            'is_active' => true,
        ]);

        $repeatClient = Customer::create([
            'name' => 'Reem Al-Kuwari',
            'phone' => '+97455889900',
            'branch' => 'old_airport',
        ]);

        // Visit A on 2026-12-10 at Al Wakrah (must NEVER leak into 2026-12-18 lookup)
        $visitA = Appointment::create([
            'branch' => 'wakrah',
            'customer_id' => $repeatClient->id,
            'customer_name' => $repeatClient->name,
            'phone' => $repeatClient->phone,
            'staff_id' => $this->wkStylist->id,
            'service_name' => 'Hair Oil Bath',
            'appointment_datetime' => '2026-12-10 15:00:00',
            'duration' => 45,
            'price' => 150,
            'status' => 'completed',
        ]);
        AppointmentService::create([
            'appointment_id' => $visitA->id,
            'service_id' => $olderSvc->id,
            'staff_id' => $this->wkStylist->id,
            'sort_order' => 0,
            'name' => 'Hair Oil Bath',
            'price' => 150,
            'duration' => 45,
        ]);

        // Visit B on 2026-12-18 at Old Airport: 5-Services Offer (all 5 chosen services) + 1 Redeemed Freebie
        $visitB = Appointment::create([
            'branch' => 'old_airport',
            'customer_id' => $repeatClient->id,
            'customer_name' => $repeatClient->name,
            'phone' => $repeatClient->phone,
            'staff_id' => $this->oaStylist->id,
            'combo_id' => $combo->id,
            'combo_name' => $combo->name,
            'freebie_package_id' => $freebiePkg->id,
            'service_name' => '5-Services Offer',
            'appointment_datetime' => '2026-12-18 11:30:00',
            'duration' => 270,
            'price' => 199,
            'status' => 'completed',
        ]);

        $pkg = ClientPackage::create([
            'customer_id' => $repeatClient->id,
            'combo_id' => $combo->id,
            'appointment_id' => $visitB->id,
            'combo_name' => $combo->name,
            'price_paid' => 199,
            'quantity_included' => 5,
            'validity_days' => 7,
            'purchased_at' => '2026-12-18 11:30:00',
            'expires_at' => '2026-12-25 23:59:59',
            'status' => 'completed',
        ]);

        // 3 services stored on appointment_services + 2 more stored on client_package_services to test full deduplicated union
        foreach ([$haircut, $blowdry, $manicure] as $idx => $svc) {
            AppointmentService::create([
                'appointment_id' => $visitB->id,
                'service_id' => $svc->id,
                'combo_id' => $combo->id,
                'combo_name' => $combo->name,
                'client_package_id' => $pkg->id,
                'staff_id' => $this->oaStylist->id,
                'sort_order' => $idx,
                'name' => $svc->name,
                'price' => 0,
                'duration' => $svc->duration,
            ]);
        }

        foreach ([$haircut, $blowdry, $manicure, $pedicure, $facial] as $svc) {
            ClientPackageService::create([
                'client_package_id' => $pkg->id,
                'service_id' => $svc->id,
                'service_name' => $svc->name,
                'status' => 'redeemed',
                'redeemed_appointment_id' => $visitB->id,
                'redeemed_at' => '2026-12-18 11:30:00',
            ]);
        }

        $freebieCredit = ClientFreebieCredit::create([
            'customer_id' => $repeatClient->id,
            'package_id' => $freebiePkg->id,
            'anchor_appointment_id' => $visitB->id,
            'slot_number' => 1,
            'status' => ClientFreebieCredit::STATUS_REDEEMED,
            'redeemed_service_id' => $freebieSvc->id,
            'redemption_appointment_id' => $visitB->id,
            'redeemed_at' => '2026-12-18 11:30:00',
            'expires_at' => '2026-12-25 23:59:59',
        ]);

        AppointmentService::create([
            'appointment_id' => $visitB->id,
            'service_id' => $freebieSvc->id,
            'freebie_package_id' => $freebiePkg->id,
            'freebie_credit_id' => $freebieCredit->id,
            'is_freebie_redemption' => true,
            'staff_id' => $this->oaAssistant->id,
            'sort_order' => 10,
            'name' => $freebieSvc->name,
            'price' => 0,
            'duration' => 15,
        ]);

        // 1. Lookup for 2026-12-18 returns ONLY Visit B (Old Airport, all 5 individual services + 1 separate freebie)
        $lookup = $this->actingAs($this->admin)
            ->getJson(route('staff-complaints.lookup-bookings', [
                'date' => '2026-12-18',
                'customer_id' => $repeatClient->id,
                'customer_name' => $repeatClient->name,
                'customer_phone' => $repeatClient->phone,
            ]))
            ->assertOk()
            ->assertJsonPath('found', true)
            ->assertJsonPath('branch', 'old_airport')
            ->assertJsonPath('appointment_id', $visitB->id)
            ->json();

        $paidNames = collect($lookup['paid_services'])->pluck('name')->all();
        $freebieNames = collect($lookup['freebie_services'])->pluck('name')->all();

        $this->assertEqualsCanonicalizing(
            ['Luxury Haircut', 'Silk Blowdry', 'Gel Manicure', 'Spa Pedicure', 'Hydra Facial'],
            $paidNames
        );
        $this->assertNotContains('Hair Oil Bath', $paidNames);
        $this->assertSame(['Eyebrow Threading'], $freebieNames);
        $this->assertTrue($lookup['freebie_services'][0]['is_freebie']);

        // 2. Lookup for a date with NO booking returns found=false cleanly
        $this->actingAs($this->admin)
            ->getJson(route('staff-complaints.lookup-bookings', [
                'date' => '2026-12-22',
                'customer_id' => $repeatClient->id,
                'customer_name' => $repeatClient->name,
                'customer_phone' => $repeatClient->phone,
            ]))
            ->assertOk()
            ->assertJsonPath('found', false)
            ->assertJsonCount(0, 'services_received');

        // 3. Submit complaint with auto-pulled full services_received breakdown (5 paid + 1 freebie)
        $storeRes = $this->actingAs($this->admin)
            ->postJson(route('staff-complaints.store'), [
                'complaint_date' => '2026-12-18',
                'complaint_time' => '11:30',
                'branch' => 'old_airport',
                'appointment_id' => $visitB->id,
                'customer_name' => $repeatClient->name,
                'customer_phone' => $repeatClient->phone,
                'services_received' => $lookup['services_received'],
                'category' => 'Service Quality',
                'staff_ids' => [$this->oaStylist->id, $this->oaAssistant->id],
                'what_happened' => 'Client felt the Hydra Facial step was rushed and threading caused redness.',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $complaint = StaffComplaint::findOrFail($storeRes->json('entry.id'));
        $this->assertSame($visitB->id, $complaint->appointment_id);
        $this->assertSame($haircut->id, $complaint->service_id);
        $this->assertCount(5, $complaint->paidServicesReceived());
        $this->assertCount(1, $complaint->freebieServicesReceived());
        $this->assertSame('Eyebrow Threading', $complaint->freebieServicesReceived()[0]['name']);

        // 4. Complaints UI displays Client + Appointment Date at top of Log Complaint modal,
        //    links all 3 catalog groups, and renders all 5 individual services + separate Freebies Included
        $staffHtml = $this->actingAs($this->admin)
            ->get(route('staffs.index', ['tab' => 'complaints']))
            ->assertOk()
            ->getContent();

        $modalStart = strpos($staffHtml, 'id="logComplaintModal"');
        $this->assertNotFalse($modalStart);
        $clientPos = strpos($staffHtml, 'id="coQaClientQuery"', $modalStart);
        $datePos = strpos($staffHtml, 'id="coQaDate"', $modalStart);
        $branchPos = strpos($staffHtml, 'id="coQaBranch"', $modalStart);
        $this->assertNotFalse($clientPos);
        $this->assertNotFalse($datePos);
        $this->assertNotFalse($branchPos);
        $this->assertLessThan($branchPos, $clientPos);
        $this->assertLessThan($branchPos, $datePos);

        $this->assertStringContainsString('5-Services Offer', $staffHtml);
        $this->assertStringContainsString('Hydra Facial + 1 Freebie', $staffHtml);
        $this->assertStringContainsString('Luxury Haircut', $staffHtml);
        $this->assertStringContainsString('Silk Blowdry', $staffHtml);
        $this->assertStringContainsString('Gel Manicure', $staffHtml);
        $this->assertStringContainsString('Spa Pedicure', $staffHtml);
        $this->assertStringContainsString('Hydra Facial', $staffHtml);
        $this->assertStringContainsString('Freebies Included', $staffHtml);
        $this->assertStringContainsString('Eyebrow Threading', $staffHtml);
    }

    public function test_edit_incident_details_updates_metadata_reconciles_hr_rows_and_preserves_rbac(): void
    {
        $svcA = Service::create(['name' => 'Signature Keratin', 'category' => 'Hair', 'price' => 350, 'duration' => 120]);
        $svcB = Service::create(['name' => 'Spa Pedicure', 'category' => 'Nails', 'price' => 130, 'duration' => 60]);
        $combo = Combo::create([
            'name' => '3-Services Express Combo',
            'price' => 149,
            'quantity_included' => 3,
            'validity_days' => 7,
            'default_duration' => 90,
            'status' => 'active',
        ]);

        $complaint = StaffComplaint::create([
            'complaint_date' => '2026-12-10',
            'complaint_time' => '10:30:00',
            'branch' => 'old_airport',
            'customer_name' => 'Mariam Client',
            'customer_phone' => '+97455123456',
            'service_id' => $svcA->id,
            'services_received' => [
                ['type' => 'service', 'id' => $svcA->id, 'name' => $svcA->name, 'is_freebie' => false],
            ],
            'category' => 'Service Quality',
            'description' => 'Initial complaint description.',
            'what_happened' => 'Initial complaint description.',
        ]);
        $complaint->staffMembers()->sync([$this->oaStylist->id, $this->oaAssistant->id]);

        // Admin creates HR resolutions for both initial staff members
        $this->actingAs($this->admin)
            ->postJson(route('staff-complaints.resolve', $complaint), [
                'staff' => [
                    $this->oaStylist->id => [
                        'mistake' => 'yes',
                        'deduction' => 'yes',
                        'deduction_amount' => 50,
                        'notice' => '1',
                        'corrective_action' => 'Retrain on keratin timing.',
                    ],
                    $this->oaAssistant->id => [
                        'mistake' => 'yes',
                        'deduction' => 'yes',
                        'deduction_amount' => 30,
                        'notice' => '1',
                        'corrective_action' => 'Double-check station prep.',
                    ],
                ],
            ])
            ->assertOk();

        $this->assertDatabaseHas('staff_deductions', ['complaint_id' => $complaint->id, 'staff_id' => $this->oaStylist->id, 'amount' => 50]);
        $this->assertDatabaseHas('staff_deductions', ['complaint_id' => $complaint->id, 'staff_id' => $this->oaAssistant->id, 'amount' => 30]);
        $this->assertDatabaseHas('staff_notices', ['complaint_id' => $complaint->id, 'staff_id' => $this->oaStylist->id]);
        $this->assertDatabaseHas('staff_notices', ['complaint_id' => $complaint->id, 'staff_id' => $this->oaAssistant->id]);

        // Admin edits incident metadata: Date, Time, Branch, Category, Staff Involved (drop oaStylist, keep oaAssistant, add wkStylist), and Services Received
        $updatedServices = [
            ['type' => 'combo', 'id' => $combo->id, 'name' => $combo->name, 'is_freebie' => false],
            ['type' => 'service', 'id' => $svcB->id, 'name' => $svcB->name, 'is_freebie' => true, 'source_label' => 'Freebie'],
        ];

        $this->actingAs($this->admin)
            ->put(route('staff-complaints.update', $complaint), [
                'complaint_date' => '2026-12-16',
                'complaint_time' => '17:45',
                'branch' => 'wakrah',
                'category' => 'Wait Time',
                'staff_ids' => [$this->oaAssistant->id, $this->wkStylist->id],
                'services_received' => json_encode($updatedServices),
                'what_happened' => 'Updated: client waited 35 minutes at Al Wakrah before pedicure began.',
                'corrective_action' => 'Improved queue handoff protocol.',
                'manager_feedback' => 'Rhea reviewed shift handoff.',
            ])
            ->assertRedirect(route('staffs.index', ['tab' => 'complaints']));

        $complaint->refresh();
        $this->assertSame('2026-12-16', $complaint->complaint_date->toDateString());
        $this->assertSame('17:45', substr((string) $complaint->complaint_time, 0, 5));
        $this->assertSame('wakrah', $complaint->branch);
        $this->assertSame('Wait Time', $complaint->category);
        $this->assertEqualsCanonicalizing(
            [$this->oaAssistant->id, $this->wkStylist->id],
            $complaint->staffMembers()->pluck('staff.id')->all()
        );
        $this->assertCount(1, $complaint->paidServicesReceived());
        $this->assertSame('3-Services Express Combo', $complaint->paidServicesReceived()[0]['name']);
        $this->assertCount(1, $complaint->freebieServicesReceived());
        $this->assertSame('Spa Pedicure', $complaint->freebieServicesReceived()[0]['name']);

        // Orphaned HR deduction & notice for removed staff (oaStylist) are cleanly deleted
        $this->assertDatabaseMissing('staff_deductions', [
            'complaint_id' => $complaint->id,
            'staff_id' => $this->oaStylist->id,
        ]);
        $this->assertDatabaseMissing('staff_notices', [
            'complaint_id' => $complaint->id,
            'staff_id' => $this->oaStylist->id,
        ]);

        // Kept staff (oaAssistant) deduction & notice stay synced with updated date/category and complaint total recalculates to 30
        $keptDeduction = StaffDeduction::where('complaint_id', $complaint->id)
            ->where('staff_id', $this->oaAssistant->id)
            ->firstOrFail();
        $this->assertSame('2026-12-16', $keptDeduction->deduction_date->toDateString());
        $this->assertStringContainsString('Wait Time', $keptDeduction->reason);
        $this->assertSame(30.0, (float) $complaint->deduction_amount);

        $keptNotice = StaffNotice::where('complaint_id', $complaint->id)
            ->where('staff_id', $this->oaAssistant->id)
            ->firstOrFail();
        $this->assertStringContainsString('Wait Time', $keptNotice->subject);

        // Authorized non-admin manager CAN edit incident metadata, while HR fields remain strictly 403
        $manager = User::factory()->create([
            'name' => 'Rhea Manager',
            'email' => 'rhea.editmeta@laleen.qa',
            'role' => 'salon_manager',
            'is_active' => true,
            'permissions' => ['staff' => 'edit'],
        ]);

        $this->actingAs($manager)
            ->putJson(route('staff-complaints.update', $complaint), [
                'complaint_date' => '2026-12-17',
                'complaint_time' => '18:00',
                'branch' => 'wakrah',
                'category' => 'Staff Behavior',
                'staff_ids' => [$this->wkStylist->id],
                'services_received' => [
                    ['type' => 'service', 'id' => $svcB->id, 'name' => $svcB->name, 'is_freebie' => false],
                ],
                'what_happened' => 'Manager updated incident details after verifying camera footage.',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $complaint->refresh();
        $this->assertSame('2026-12-17', $complaint->complaint_date->toDateString());
        $this->assertSame('Staff Behavior', $complaint->category);
        $this->assertSame([$this->wkStylist->id], $complaint->staffMembers()->pluck('staff.id')->all());

        // Edit Incident Details modal exposes all editable metadata fields
        $complaintsPage = $this->actingAs($this->admin)
            ->get(route('staffs.index', ['tab' => 'complaints']))
            ->assertOk();
        $complaintsPage->assertSee('id="editCoDate"', false)
            ->assertSee('id="editCoTime"', false)
            ->assertSee('id="editCoBranch"', false)
            ->assertSee('id="editCoCategory"', false)
            ->assertSee('id="editCoStaffWrap"', false)
            ->assertSee('id="editCoServiceInput"', false)
            ->assertSee('id="editCoWhatHappened"', false)
            ->assertSee('id="editCoCorrectiveAction"', false)
            ->assertSee('id="editCoManagerFeedback"', false);

        // Non-admin still gets 403 when trying to send HR-only resolution updates or hitting resolve endpoint
        $this->actingAs($manager)
            ->putJson(route('staff-complaints.update', $complaint), [
                'is_staff_mistake' => true,
                'deduction_applied' => 'Y',
                'deduction_amount' => 100,
            ])
            ->assertForbidden();

        $this->actingAs($manager)
            ->postJson(route('staff-complaints.resolve', $complaint), [
                'staff' => [
                    $this->wkStylist->id => ['mistake' => 'yes', 'deduction' => 'yes', 'deduction_amount' => 100],
                ],
            ])
            ->assertForbidden();
    }
}
