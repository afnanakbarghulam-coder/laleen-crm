<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\AppointmentService;
use App\Models\Service;
use App\Models\ServiceFreebiePackage;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CalendarUnassignedAndMultiServiceAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Staff $jannat;
    private Staff $selerin;
    private Staff $aasmaOff;
    private Staff $pakizaBusy;
    private Staff $ahanaUnskilled;
    private Service $svcProtein;
    private Service $svcLashLifting;
    private ServiceFreebiePackage $freebiePkg;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
        ]);

        // Wed, 9 Dec 2026
        $this->jannat = Staff::create([
            'name' => 'Jannat',
            'branch' => 'old_airport',
            'availability_status' => 'present',
            'bookable' => true,
            'working_hours' => ['start' => '10:00', 'end' => '22:00'],
        ]);

        $this->selerin = Staff::create([
            'name' => 'Selerin',
            'branch' => 'old_airport',
            'availability_status' => 'present',
            'bookable' => true,
            'working_hours' => ['start' => '10:00', 'end' => '22:00'],
        ]);

        $this->aasmaOff = Staff::create([
            'name' => 'Aasma',
            'branch' => 'old_airport',
            'availability_status' => 'present',
            'weekly_off' => ['Wednesday'],
            'bookable' => true,
            'working_hours' => ['start' => '10:00', 'end' => '22:00'],
        ]);

        $this->pakizaBusy = Staff::create([
            'name' => 'Pakiza',
            'branch' => 'old_airport',
            'availability_status' => 'present',
            'bookable' => true,
            'working_hours' => ['start' => '10:00', 'end' => '22:00'],
        ]);

        $this->ahanaUnskilled = Staff::create([
            'name' => 'Ahana',
            'branch' => 'old_airport',
            'availability_status' => 'present',
            'bookable' => true,
            'working_hours' => ['start' => '10:00', 'end' => '22:00'],
        ]);

        $this->svcProtein = Service::create([
            'name' => 'Protein Treatment',
            'category' => 'Hair Treatment',
            'price' => 550,
            'duration' => 180,
        ]);

        $this->svcLashLifting = Service::create([
            'name' => 'Eyelashes Lifting',
            'category' => 'Lashes',
            'price' => 180,
            'duration' => 60,
        ]);

        // Realistic split salon skills: Jannat does Hair (Protein), Selerin & Pakiza do Lashes; Ahana has neither.
        $this->svcProtein->staff()->sync([$this->jannat->id]);
        $this->svcLashLifting->staff()->sync([$this->selerin->id, $this->pakizaBusy->id]);

        $this->freebiePkg = ServiceFreebiePackage::create([
            'name' => 'Protein + Free Lash',
            'anchor_service_id' => $this->svcProtein->id,
            'price' => 550,
            'free_choices_count' => 1,
            'validity_days' => 7,
            'is_active' => true,
        ]);
        $this->freebiePkg->eligibleServices()->sync([$this->svcLashLifting->id]);
    }

    public function test_unassigned_timed_service_plus_freebies_and_off_grid_bookings_appear_in_unscheduled_sidebar_with_time_badge(): void
    {
        $date = '2026-12-09';

        // 1. Exact bug scenario: Pending booking at 17:00, staff_id = null, Service + Freebies
        $unassignedTimed = Appointment::create([
            'customer_name' => 'ميمونه فيصل',
            'phone' => '+97470510909',
            'service_name' => 'Protein Treatment, Eyelashes Lifting',
            'branch' => 'old_airport',
            'staff_id' => null,
            'freebie_package_id' => $this->freebiePkg->id,
            'booking_date' => $date,
            'start_time' => '17:00:00',
            'appointment_datetime' => Carbon::parse("{$date} 17:00:00"),
            'price' => 550,
            'status' => 'pending',
        ]);

        AppointmentService::create([
            'appointment_id' => $unassignedTimed->id,
            'service_id' => $this->svcProtein->id,
            'staff_id' => null,
            'freebie_package_id' => $this->freebiePkg->id,
            'is_freebie_redemption' => false,
            'name' => 'Protein Treatment',
            'price' => 550,
            'original_price' => 550,
            'duration' => 180,
            'sort_order' => 0,
            'start_time' => Carbon::parse("{$date} 17:00:00"),
        ]);

        AppointmentService::create([
            'appointment_id' => $unassignedTimed->id,
            'service_id' => $this->svcLashLifting->id,
            'staff_id' => null,
            'freebie_package_id' => $this->freebiePkg->id,
            'is_freebie_redemption' => true,
            'name' => 'Eyelashes Lifting',
            'price' => 0,
            'original_price' => 180,
            'discount_amount' => 180,
            'duration' => 60,
            'sort_order' => 1,
            'start_time' => Carbon::parse("{$date} 20:00:00"),
        ]);

        // 2. Timed booking assigned to a remote / off-grid staff member (no column rendered on Old Airport)
        $offGridStaff = Staff::create([
            'name' => 'Remote Archivist',
            'branch' => 'wakrah',
            'is_remote' => true,
            'availability_status' => 'present',
            'bookable' => false,
        ]);

        $offGridAppt = Appointment::create([
            'customer_name' => 'Off Grid Client',
            'phone' => '+97455001122',
            'service_name' => 'Eyelashes Lifting',
            'branch' => 'old_airport',
            'staff_id' => $offGridStaff->id,
            'booking_date' => $date,
            'start_time' => '15:30:00',
            'appointment_datetime' => Carbon::parse("{$date} 15:30:00"),
            'price' => 180,
            'status' => 'pending',
        ]);

        // 3. Normal scheduled booking on active staff column (must NOT appear in Unscheduled)
        $scheduledAppt = Appointment::create([
            'customer_name' => 'Assigned Client',
            'phone' => '+97455112233',
            'service_name' => 'Eyelashes Lifting',
            'branch' => 'old_airport',
            'staff_id' => $this->selerin->id,
            'booking_date' => $date,
            'start_time' => '14:00:00',
            'appointment_datetime' => Carbon::parse("{$date} 14:00:00"),
            'price' => 180,
            'status' => 'pending',
        ]);

        // Verify SSR calendar page includes timed unassigned card + requested time badge + Service + Freebies badge
        $pageResp = $this->actingAs($this->admin)
            ->get("/appointments-calendar?branch=old_airport&date={$date}");
        $pageResp->assertOk();
        $pageResp->assertSee('ميمونه فيصل');
        $pageResp->assertSee('5:00 PM');
        $pageResp->assertSee('Service + Freebies');
        $pageResp->assertSee('Off Grid Client');

        // Verify calendarData JSON payload guarantees zero invisible bookings
        $dataResp = $this->actingAs($this->admin)
            ->getJson("/appointments-calendar-data?view=day&branch=old_airport&date={$date}");
        $dataResp->assertOk();

        $pending = collect($dataResp->json('pending_time_bookings'));
        $grid = $dataResp->json('appointments');

        $maymounaCard = $pending->firstWhere('id', $unassignedTimed->id);
        $this->assertNotNull($maymounaCard, 'Unassigned timed booking must appear in Unscheduled (Today).');
        $this->assertTrue($maymounaCard['has_time']);
        $this->assertSame('5:00 PM', $maymounaCard['requested_time']);
        $this->assertSame('17:00', $maymounaCard['requested_time_24']);
        $this->assertSame('Service + Freebies', $maymounaCard['offer_label']);
        $this->assertSame('unassigned', $maymounaCard['queue_reason']);
        $this->assertSame(240, $maymounaCard['duration']);

        $offGridCard = $pending->firstWhere('id', $offGridAppt->id);
        $this->assertNotNull($offGridCard, 'Off-grid staff booking must appear in Unscheduled (Today) rather than disappearing.');
        $this->assertSame('3:30 PM', $offGridCard['requested_time']);
        $this->assertSame('off_grid_staff', $offGridCard['queue_reason']);

        $this->assertNull($pending->firstWhere('id', $scheduledAppt->id), 'Assigned active-column booking must stay out of Unscheduled.');
        $this->assertArrayNotHasKey('', $grid, 'Calendar grid must never collect unassigned slices under an empty key.');
        $this->assertArrayNotHasKey($offGridStaff->id, $grid);
        $this->assertArrayHasKey($this->selerin->id, $grid);
    }

    public function test_assigning_unassigned_timed_booking_moves_it_from_unscheduled_onto_staff_grid(): void
    {
        $date = '2026-12-09';

        $booking = Appointment::create([
            'customer_name' => 'Timed Unassigned Lash',
            'phone' => '+97470519999',
            'service_name' => 'Eyelashes Lifting',
            'branch' => 'old_airport',
            'staff_id' => null,
            'booking_date' => $date,
            'start_time' => '17:00:00',
            'appointment_datetime' => Carbon::parse("{$date} 17:00:00"),
            'price' => 180,
            'status' => 'pending',
        ]);

        // Initially present in Unscheduled (Today)
        $before = $this->actingAs($this->admin)
            ->getJson("/appointments-calendar-data?view=day&branch=old_airport&date={$date}")
            ->assertOk();
        $this->assertNotNull(collect($before->json('pending_time_bookings'))->firstWhere('id', $booking->id));

        // Drag/drop assign onto Selerin at 17:00
        $this->actingAs($this->admin)
            ->patchJson("/appointments/{$booking->id}/reschedule", [
                'appointment_datetime' => "{$date}T17:00",
                'staff_id' => $this->selerin->id,
                'branch' => 'old_airport',
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        // Moves out of Unscheduled (Today) and appears on Selerin's column at 17:00
        $after = $this->actingAs($this->admin)
            ->getJson("/appointments-calendar-data?view=day&branch=old_airport&date={$date}")
            ->assertOk();
        $this->assertNull(collect($after->json('pending_time_bookings'))->firstWhere('id', $booking->id));

        $selerinSlices = collect($after->json("appointments.{$this->selerin->id}") ?? []);
        $placed = $selerinSlices->firstWhere('id', $booking->id);
        $this->assertNotNull($placed);
        $this->assertSame('17:00', $placed['start']);
    }

    public function test_edit_booking_excludes_self_conflict_supports_per_service_staff_exact_reasons_and_non_blocking_override(): void
    {
        $date = '2026-12-09';

        // Make Pakiza busy 5:00-6:30 PM on another client's booking
        Appointment::create([
            'customer_name' => 'Other Busy Client',
            'phone' => '+97455009988',
            'service_name' => 'Eyelashes Lifting',
            'branch' => 'old_airport',
            'staff_id' => $this->pakizaBusy->id,
            'booking_date' => $date,
            'start_time' => '17:00:00',
            'appointment_datetime' => Carbon::parse("{$date} 17:00:00"),
            'hold_duration' => 90,
            'price' => 180,
            'status' => 'pending',
        ]);
        // Give Pakiza's busy booking an explicit 90m appointment_service line (5:00-6:30 PM)
        $busyAppt = Appointment::where('customer_name', 'Other Busy Client')->firstOrFail();
        AppointmentService::create([
            'appointment_id' => $busyAppt->id,
            'service_id' => $this->svcLashLifting->id,
            'staff_id' => $this->pakizaBusy->id,
            'name' => 'Eyelashes Lifting',
            'price' => 180,
            'duration' => 90,
            'start_time' => Carbon::parse("{$date} 17:00:00"),
        ]);

        // Multi-service Service + Freebies booking at 17:00 (initially assigned to Jannat for self-conflict check)
        $booking = Appointment::create([
            'customer_name' => 'ميمونه فيصل',
            'phone' => '+97470510909',
            'service_name' => 'Protein Treatment, Eyelashes Lifting',
            'branch' => 'old_airport',
            'staff_id' => $this->jannat->id,
            'freebie_package_id' => $this->freebiePkg->id,
            'booking_date' => $date,
            'start_time' => '17:00:00',
            'appointment_datetime' => Carbon::parse("{$date} 17:00:00"),
            'price' => 550,
            'status' => 'pending',
        ]);

        $lineProtein = AppointmentService::create([
            'appointment_id' => $booking->id,
            'service_id' => $this->svcProtein->id,
            'staff_id' => $this->jannat->id,
            'freebie_package_id' => $this->freebiePkg->id,
            'is_freebie_redemption' => false,
            'name' => 'Protein Treatment',
            'price' => 550,
            'original_price' => 550,
            'duration' => 180,
            'sort_order' => 0,
            'start_time' => Carbon::parse("{$date} 17:00:00"),
        ]);

        $lineLash = AppointmentService::create([
            'appointment_id' => $booking->id,
            'service_id' => $this->svcLashLifting->id,
            'staff_id' => null,
            'freebie_package_id' => $this->freebiePkg->id,
            'is_freebie_redemption' => true,
            'name' => 'Eyelashes Lifting',
            'price' => 0,
            'original_price' => 180,
            'discount_amount' => 180,
            'duration' => 60,
            'sort_order' => 1,
            'start_time' => Carbon::parse("{$date} 20:00:00"),
        ]);

        // Query per-service availability excluding the booking currently being edited
        $availResp = $this->actingAs($this->admin)->getJson(
            "/appointments-available-staff?branch=old_airport&appointment_datetime={$date}T17:00"
            . '&services[]=Protein+Treatment&services[]=Eyelashes+Lifting'
            . '&service_durations[]=180&service_durations[]=60'
            . "&include_all=1&per_service=1&exclude_appointment_id={$booking->id}"
        );
        $availResp->assertOk();
        $availResp->assertJsonPath('can_override', true);

        $perService = $availResp->json('per_service');
        $this->assertCount(2, $perService);

        // Service 1: Protein Treatment (17:00-20:00)
        $proteinStaff = collect($perService[0]['staff'])->keyBy('id');
        $this->assertTrue($proteinStaff[$this->jannat->id]['available'], 'Jannat must NOT conflict with the booking being edited.');
        $this->assertSame('Available', $proteinStaff[$this->jannat->id]['reason_label']);
        $this->assertSame('Weekly Off', $proteinStaff[$this->aasmaOff->id]['reason_label']);
        $this->assertSame('Busy 5:00–6:30 PM', $proteinStaff[$this->pakizaBusy->id]['reason_label']);
        $this->assertSame('Skill mismatch', $proteinStaff[$this->ahanaUnskilled->id]['reason_label']);

        // Service 2: Eyelashes Lifting (20:00-21:00)
        $lashStaff = collect($perService[1]['staff'])->keyBy('id');
        $this->assertTrue($lashStaff[$this->selerin->id]['available'], 'Selerin must be Available for Eyelashes Lifting.');
        $this->assertSame('Available', $lashStaff[$this->selerin->id]['reason_label']);
        $this->assertSame('Skill mismatch', $lashStaff[$this->jannat->id]['reason_label']);

        // Save booking with separate skilled staff per service (submitted in alphabetical checkbox order!)
        $updateResp = $this->actingAs($this->admin)->putJson("/appointments/{$booking->id}", [
            'customer_name' => 'ميمونه فيصل',
            'phone' => '+97470510909',
            'branch' => 'old_airport',
            'status' => 'pending',
            'appointment_datetime' => "{$date}T17:00",
            'service_name' => ['Eyelashes Lifting', 'Protein Treatment'],
            'service_line_staff' => [
                $lineProtein->id => $this->jannat->id,
                $lineLash->id => $this->selerin->id,
            ],
        ]);
        $updateResp->assertOk()->assertJson(['success' => true]);

        $lineProtein->refresh();
        $lineLash->refresh();
        $this->assertSame($this->jannat->id, (int) $lineProtein->staff_id);
        $this->assertSame($this->selerin->id, (int) $lineLash->staff_id);
        $this->assertTrue((bool) $lineLash->is_freebie_redemption, 'Service + Freebies freebie flag must be preserved.');

        // Verify booking is now completely scheduled on both columns (zero cards in Unscheduled)
        $calData = $this->actingAs($this->admin)
            ->getJson("/appointments-calendar-data?view=day&branch=old_airport&date={$date}")
            ->assertOk();
        $this->assertNull(collect($calData->json('pending_time_bookings'))->firstWhere('id', $booking->id));
        $this->assertNotNull(collect($calData->json("appointments.{$this->jannat->id}"))->firstWhere('id', $booking->id));
        $this->assertNotNull(collect($calData->json("appointments.{$this->selerin->id}"))->firstWhere('id', $booking->id));

        // Verify strict default 422 without force_assign, and non-blocking override with force_assign=1
        $this->actingAs($this->admin)->putJson("/appointments/{$booking->id}", [
            'customer_name' => 'ميمونه فيصل',
            'phone' => '+97470510909',
            'branch' => 'old_airport',
            'status' => 'pending',
            'appointment_datetime' => "{$date}T17:00",
            'service_name' => ['Eyelashes Lifting', 'Protein Treatment'],
            'service_line_staff' => [
                $lineProtein->id => $this->ahanaUnskilled->id,
                $lineLash->id => $this->selerin->id,
            ],
        ])->assertStatus(422)->assertJson(['reason' => 'missing_skill']);

        // Chat Agent, Salon Manager, and Admin can assign with explicit force_assign=1
        $chatAgent = User::factory()->create([
            'role' => 'agent',
            'is_active' => true,
            'permissions' => User::ROLE_PERMISSION_PRESETS['agent'],
        ]);
        $this->actingAs($chatAgent)->putJson("/appointments/{$booking->id}", [
            'customer_name' => 'ميمونه فيصل',
            'phone' => '+97470510909',
            'branch' => 'old_airport',
            'status' => 'pending',
            'appointment_datetime' => "{$date}T17:00",
            'service_name' => ['Eyelashes Lifting', 'Protein Treatment'],
            'service_line_staff' => [
                $lineProtein->id => $this->ahanaUnskilled->id,
                $lineLash->id => $this->selerin->id,
            ],
            'force_assign' => 1,
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertSame($this->ahanaUnskilled->id, (int) $lineProtein->fresh()->staff_id);

        $salonManager = User::factory()->create([
            'role' => 'salon_manager',
            'is_active' => true,
            'permissions' => User::ROLE_PERMISSION_PRESETS['salon_manager'],
        ]);
        $this->actingAs($salonManager)->putJson("/appointments/{$booking->id}", [
            'customer_name' => 'ميمونه فيصل',
            'phone' => '+97470510909',
            'branch' => 'old_airport',
            'status' => 'pending',
            'appointment_datetime' => "{$date}T17:00",
            'service_name' => ['Eyelashes Lifting', 'Protein Treatment'],
            'service_line_staff' => [
                $lineProtein->id => $this->aasmaOff->id,
                $lineLash->id => $this->selerin->id,
            ],
            'force_assign' => 1,
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertSame($this->aasmaOff->id, (int) $lineProtein->fresh()->staff_id);
    }

    public function test_duplicate_length_tiered_catalog_services_do_not_inflate_duration_to_840m_and_match_skills(): void
    {
        $date = '2026-12-09';

        // Replicate production catalog: 4 length-tiered rows sharing the exact name "Botox Treatment" @ 210m each
        foreach ([450, 550, 650, 750] as $tierPrice) {
            Service::create([
                'name' => 'Botox Treatment',
                'category' => 'Hair Treatment',
                'price' => $tierPrice,
                'duration' => 210,
            ]);
        }

        // Also add 3 extra length-tiered rows for "Protein Treatment" (4 rows total)
        $proteinTiers = [];
        foreach ([650, 750, 850] as $tierPrice) {
            $proteinTiers[] = Service::create([
                'name' => 'Protein Treatment',
                'category' => 'Hair Treatment',
                'price' => $tierPrice,
                'duration' => 180,
            ]);
        }

        // Jannat is only mapped to 1 of the 4 Protein Treatment tier rows
        $this->svcProtein->staff()->sync([]);
        $proteinTiers[1]->staff()->sync([$this->jannat->id]);

        // Unscheduled Ginni — Botox Treatment (no appointment_services rows, relying on catalog duration lookup)
        $ginni = Appointment::create([
            'customer_name' => 'Ginni',
            'phone' => '+97455334455',
            'service_name' => 'Botox Treatment',
            'branch' => 'old_airport',
            'staff_id' => null,
            'booking_date' => $date,
            'start_time' => null,
            'appointment_datetime' => Carbon::parse("{$date} 00:00:00"),
            'price' => 450,
            'status' => 'pending',
        ]);

        $calResp = $this->actingAs($this->admin)
            ->getJson("/appointments-calendar-data?view=day&branch=old_airport&date={$date}")
            ->assertOk();

        $ginniCard = collect($calResp->json('pending_time_bookings'))->firstWhere('id', $ginni->id);
        $this->assertNotNull($ginniCard);
        $this->assertSame(210, $ginniCard['duration'], 'Botox Treatment duration must be 210m, never inflated to 840m.');

        // Verify Jannat is still recognized as Available for Protein Treatment despite 4 duplicate-named catalog rows
        $availResp = $this->actingAs($this->admin)
            ->getJson("/appointments-available-staff?branch=old_airport&appointment_datetime={$date}T17:00&services[]=Protein+Treatment&include_all=1")
            ->assertOk();

        $jannatRow = collect($availResp->json('staff'))->firstWhere('id', $this->jannat->id);
        $this->assertNotNull($jannatRow);
        $this->assertTrue($jannatRow['available'], 'Staff holding any length-tier variant row must qualify for Protein Treatment.');
        $this->assertSame('Available', $jannatRow['reason_label']);
    }
}
