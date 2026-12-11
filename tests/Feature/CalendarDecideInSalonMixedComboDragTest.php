<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\AppointmentService;
use App\Models\ClientPackage;
use App\Models\Combo;
use App\Models\Service;
use App\Models\Staff;
use App\Models\StaffTimeOff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CalendarDecideInSalonMixedComboDragTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Staff $anita;
    private Staff $babita;
    private Staff $mithu;
    private Service $svcRootHighlights;
    private Service $svcBlowdry;
    private Service $svcManicure;
    private Combo $luxury4Combo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->anita = Staff::create([
            'name' => 'Anita',
            'branch' => 'wakrah',
            'availability_status' => 'present',
            'bookable' => true,
        ]);

        // Babita & Mithu are on shift at Al Wakrah but do NOT have Root highlights skill
        $this->babita = Staff::create([
            'name' => 'Babita',
            'branch' => 'wakrah',
            'availability_status' => 'present',
            'bookable' => true,
        ]);

        $this->mithu = Staff::create([
            'name' => 'Mithu',
            'branch' => 'wakrah',
            'availability_status' => 'present',
            'bookable' => true,
        ]);

        $this->svcRootHighlights = Service::create([
            'name' => 'Root highlights',
            'category' => 'Hair',
            'price' => 280,
            'duration' => 60,
        ]);

        $this->svcBlowdry = Service::create([
            'name' => 'Luxury Blowdry',
            'category' => 'Hair',
            'price' => 100,
            'duration' => 45,
        ]);

        $this->svcManicure = Service::create([
            'name' => 'Classic Manicure',
            'category' => 'Nails',
            'price' => 80,
            'duration' => 45,
        ]);

        // Only Anita is skilled in Root highlights
        $this->svcRootHighlights->staff()->sync([$this->anita->id]);
        $this->svcBlowdry->staff()->sync([$this->anita->id]);
        $this->svcManicure->staff()->sync([$this->anita->id]);

        $this->luxury4Combo = Combo::create([
            'name' => '4 luxury services',
            'price' => 199,
            'quantity_included' => 4,
            'validity_days' => 30,
            'status' => 'active',
        ]);
        $this->luxury4Combo->services()->sync([
            $this->svcRootHighlights->id,
            $this->svcBlowdry->id,
            $this->svcManicure->id,
        ]);
    }

    private function createMixedBooking(Carbon $visitDate, string $customerName = 'Nishika', string $phone = '+97455990011'): Appointment
    {
        $res = $this->actingAs($this->admin)->postJson(route('appointments.store'), [
            'booking_agent_id' => 'salon_staff',
            'customer_name' => $customerName,
            'phone' => $phone,
            'appointment_datetime' => $visitDate->format('Y-m-d\TH:i'),
            'branch' => 'wakrah',
            'staff_id' => $this->anita->id,
            'service_name' => ['Root highlights'],
            'packages' => [[
                'combo_id' => $this->luxury4Combo->id,
                'immediate_service_ids' => [],
                'pending_service_ids' => [],
            ]],
        ]);

        $res->assertCreated()->assertJsonPath('success', true);

        return Appointment::with(['appointmentServices', 'clientPackages.combo', 'clientPackages.services'])
            ->findOrFail($res->json('appointment.id'));
    }

    public function test_calendar_flags_decide_in_salon_across_day_3day_week_month_and_unscheduled_for_all_booking_types(): void
    {
        $visitDay = Carbon::parse('2026-12-16 11:00:00', 'Asia/Qatar');
        $dateStr = $visitDay->toDateString();

        // (A) Standalone Decide in Salon booking
        $standaloneRes = $this->actingAs($this->admin)->postJson(route('appointments.store'), [
            'booking_agent_id' => 'salon_staff',
            'customer_name' => 'Mona Standalone',
            'phone' => '+97455110001',
            'appointment_datetime' => $visitDay->copy()->setTime(14, 0)->format('Y-m-d\TH:i'),
            'branch' => 'wakrah',
            'staff_id' => $this->anita->id,
            'decide_in_salon' => true,
        ]);
        $standaloneRes->assertCreated();
        $standaloneId = (int) $standaloneRes->json('appointment.id');

        // (B) Combo-only Decide in Salon booking
        $comboOnlyRes = $this->actingAs($this->admin)->postJson(route('appointments.store'), [
            'booking_agent_id' => 'salon_staff',
            'customer_name' => 'Sara ComboOnly',
            'phone' => '+97455110002',
            'appointment_datetime' => $visitDay->copy()->setTime(15, 0)->format('Y-m-d\TH:i'),
            'branch' => 'wakrah',
            'staff_id' => $this->anita->id,
            'packages' => [[
                'combo_id' => $this->luxury4Combo->id,
                'immediate_service_ids' => [],
                'pending_service_ids' => [],
            ]],
        ]);
        $comboOnlyRes->assertCreated();
        $comboOnlyId = (int) $comboOnlyRes->json('appointment.id');
        $comboOnlyPkg = ClientPackage::where('appointment_id', $comboOnlyId)->firstOrFail();

        // (C) Mixed booking: Root highlights + 4 luxury services (Decide in Salon)
        $mixed = $this->createMixedBooking($visitDay->copy()->setTime(11, 0), 'Nishika Mixed', '+97455110003');
        $mixedLine = $mixed->appointmentServices->firstOrFail();
        $mixedPkg = $mixed->clientPackages->firstOrFail();

        // (D) Unassigned timed combo-only Decide in Salon booking
        $unassignedRes = $this->actingAs($this->admin)->postJson(route('appointments.store'), [
            'booking_agent_id' => 'salon_staff',
            'customer_name' => 'Layla Unassigned',
            'phone' => '+97455110004',
            'appointment_datetime' => $visitDay->copy()->setTime(16, 0)->format('Y-m-d\TH:i'),
            'branch' => 'wakrah',
            'staff_id' => null,
            'packages' => [[
                'combo_id' => $this->luxury4Combo->id,
                'immediate_service_ids' => [],
                'pending_service_ids' => [],
            ]],
        ]);
        $unassignedRes->assertCreated();
        $unassignedId = (int) $unassignedRes->json('appointment.id');
        $unassignedPkg = ClientPackage::where('appointment_id', $unassignedId)->firstOrFail();

        // 1. Day View
        $dayRes = $this->actingAs($this->admin)->getJson(route('appointments.calendar_data', [
            'view' => 'day',
            'date' => $dateStr,
            'branch' => 'wakrah',
        ]));
        $dayRes->assertOk();

        $anitaSlices = collect($dayRes->json('appointments.' . $this->anita->id) ?? []);

        $sliceA = $anitaSlices->firstWhere('id', $standaloneId);
        $this->assertNotNull($sliceA);
        $this->assertTrue($sliceA['is_decide_in_salon']);
        $this->assertTrue($sliceA['decide_in_salon']);

        $sliceB = $anitaSlices->firstWhere('id', $comboOnlyId);
        $this->assertNotNull($sliceB);
        $this->assertTrue($sliceB['is_decide_in_salon']);
        $this->assertTrue($sliceB['is_combo_tbd']);
        $this->assertSame('4 luxury services', $sliceB['combo_name']);
        $this->assertSame($comboOnlyPkg->id, $sliceB['client_package_id']);

        $mixedSlices = $anitaSlices->where('id', $mixed->id)->values();
        $this->assertCount(2, $mixedSlices, 'Mixed booking must emit 2 separate draggable slices on Day view');

        $concreteSlice = $mixedSlices->firstWhere('appointment_service_id', $mixedLine->id);
        $comboHoldSlice = $mixedSlices->firstWhere('client_package_id', $mixedPkg->id);
        $this->assertNotNull($concreteSlice);
        $this->assertNotNull($comboHoldSlice);

        $this->assertSame('Root highlights', $concreteSlice['service_name']);
        $this->assertNull($concreteSlice['combo_name']);
        $this->assertFalse($concreteSlice['is_decide_in_salon']);
        $this->assertTrue($concreteSlice['is_split_booking']);
        $this->assertSame(2, $concreteSlice['slice_count']);

        $this->assertSame('4 luxury services', $comboHoldSlice['combo_name']);
        $this->assertNull($comboHoldSlice['appointment_service_id']);
        $this->assertTrue($comboHoldSlice['is_combo_tbd']);
        $this->assertTrue($comboHoldSlice['is_decide_in_salon']);
        $this->assertTrue($comboHoldSlice['is_split_booking']);
        $this->assertSame(2, $comboHoldSlice['slice_count']);

        // Unscheduled sidebar queue includes (D) with is_decide_in_salon & client_package_id
        $pendingQueue = collect($dayRes->json('pending_time_bookings') ?? []);
        $queueD = $pendingQueue->firstWhere('id', $unassignedId);
        $this->assertNotNull($queueD);
        $this->assertTrue($queueD['is_decide_in_salon']);
        $this->assertSame($unassignedPkg->id, $queueD['client_package_id']);

        // 2. 3-Day & Week Views
        foreach (['3day', 'week'] as $v) {
            $res = $this->actingAs($this->admin)->getJson(route('appointments.calendar_data', [
                'view' => $v,
                'date' => $dateStr,
                'branch' => 'wakrah',
            ]));
            $res->assertOk();
            $weekSlices = collect($res->json("appointments.{$this->anita->id}.{$dateStr}") ?? []);
            $this->assertTrue((bool) $weekSlices->firstWhere('id', $standaloneId)['is_decide_in_salon']);
            $this->assertTrue((bool) $weekSlices->firstWhere('id', $comboOnlyId)['is_decide_in_salon']);
            $weekMixed = $weekSlices->where('id', $mixed->id)->values();
            $this->assertCount(2, $weekMixed, "Mixed booking must emit 2 slices in {$v} view");
            $this->assertTrue((bool) $weekMixed->firstWhere('client_package_id', $mixedPkg->id)['is_decide_in_salon']);
            $this->assertFalse((bool) $weekMixed->firstWhere('appointment_service_id', $mixedLine->id)['is_decide_in_salon']);
        }

        // 3. Month View
        $monthRes = $this->actingAs($this->admin)->getJson(route('appointments.calendar_data', [
            'view' => 'month',
            'date' => $dateStr,
            'branch' => 'wakrah',
        ]));
        $monthRes->assertOk();
        $monthItems = collect($monthRes->json("appointments.{$dateStr}") ?? []);
        $this->assertTrue((bool) $monthItems->firstWhere('id', $standaloneId)['is_decide_in_salon']);
        $this->assertTrue((bool) $monthItems->firstWhere('id', $comboOnlyId)['is_decide_in_salon']);
        $this->assertTrue((bool) $monthItems->firstWhere('id', $mixed->id)['is_decide_in_salon']);

        // 4. Rendered Calendar View includes Decide in Salon badge styling and unscheduled card badge
        $calHtml = $this->actingAs($this->admin)->get(route('appointments.calendar', [
            'branch' => 'wakrah',
            'date' => $dateStr,
        ]));
        $calHtml->assertOk()
            ->assertSee('cal-decide-badge', false)
            ->assertSee('cal-month-decide-pill', false)
            ->assertSee('Layla Unassigned')
            ->assertSee('Decide in Salon');
    }

    public function test_dragging_decide_in_salon_combo_slice_on_mixed_booking_reassigns_only_combo_skips_skills_prevents_self_conflict_and_persists(): void
    {
        $visitDay = Carbon::parse('2026-12-17 11:00:00', 'Asia/Qatar');
        $dateStr = $visitDay->toDateString();

        $mixed = $this->createMixedBooking($visitDay, 'Nishika', '+97455990011');
        $rootLine = $mixed->appointmentServices->firstOrFail();
        $comboPkg = $mixed->clientPackages->firstOrFail();

        // Drag ONLY the "4 luxury services" (Decide in Salon) slice from Anita onto Babita
        // at 11:00 (same time as Root highlights on Anita -> tests parallel execution & zero false self-conflict,
        // AND Babita lacks Root highlights skill -> tests skill-mismatch bypass on undecided combo).
        $dragRes = $this->actingAs($this->admin)->patchJson(route('appointments.reschedule', $mixed->id), [
            'appointment_datetime' => $visitDay->copy()->setTime(11, 0)->format('Y-m-d\TH:i'),
            'staff_id' => $this->babita->id,
            'branch' => 'wakrah',
            'client_package_id' => $comboPkg->id,
        ]);

        $dragRes->assertOk()->assertJsonPath('success', true);

        // Verify DB persistence: Root highlights stays on Anita; 4 luxury services hold moves to Babita
        $rootLine->refresh();
        $comboPkg->refresh();
        $mixed->refresh();

        $this->assertSame($this->anita->id, (int) $rootLine->staff_id);
        $this->assertSame('11:00', Carbon::parse($rootLine->start_time)->format('H:i'));
        $this->assertSame($this->babita->id, (int) $comboPkg->hold_staff_id);
        $this->assertSame('11:00', Carbon::parse($comboPkg->hold_start_time)->format('H:i'));
        $this->assertSame($this->anita->id, (int) $mixed->staff_id);

        // Reload calendar Day view -> Root highlights in Anita's col, 4 luxury services (Decide in Salon) in Babita's col
        $dayRes = $this->actingAs($this->admin)->getJson(route('appointments.calendar_data', [
            'view' => 'day',
            'date' => $dateStr,
            'branch' => 'wakrah',
        ]));
        $dayRes->assertOk();

        $anitaCards = collect($dayRes->json('appointments.' . $this->anita->id) ?? [])->where('id', $mixed->id)->values();
        $babitaCards = collect($dayRes->json('appointments.' . $this->babita->id) ?? [])->where('id', $mixed->id)->values();

        $this->assertCount(1, $anitaCards);
        $this->assertSame('Root highlights', $anitaCards[0]['service_name']);
        $this->assertFalse($anitaCards[0]['is_decide_in_salon']);

        $this->assertCount(1, $babitaCards);
        $this->assertSame('4 luxury services', $babitaCards[0]['combo_name']);
        $this->assertSame($comboPkg->id, $babitaCards[0]['client_package_id']);
        $this->assertTrue($babitaCards[0]['is_decide_in_salon']);
        $this->assertSame('11:00', $babitaCards[0]['start']);

        // Appointment Drawer payload stays synced
        $showRes = $this->actingAs($this->admin)->getJson(route('appointments.show', $mixed->id));
        $showRes->assertOk()
            ->assertJsonPath('is_decide_in_salon', true)
            ->assertJsonPath('services.0.staff_id', $this->anita->id)
            ->assertJsonPath('combo_packages.0.client_package_id', $comboPkg->id)
            ->assertJsonPath('combo_packages.0.is_decide_in_salon', true)
            ->assertJsonPath('combo_packages.0.hold_staff_id', $this->babita->id)
            ->assertJsonPath('combo_packages.0.hold_staff_name', 'Babita');

        // Bookings list (/appointments) shows Root highlights + 4 luxury services + Decide in Salon + both staff names
        $indexRes = $this->actingAs($this->admin)->get(route('appointments.index', [
            'from_date' => $dateStr,
            'to_date' => $dateStr,
        ]));
        $indexRes->assertOk()
            ->assertSee('Nishika')
            ->assertSee('Root highlights')
            ->assertSee('4 luxury services')
            ->assertSee('Decide in Salon')
            ->assertSee('Anita, Babita');

        // Per-service availability check marks Babita available for Decide in Salon (no skill block) while skill-mismatching Root highlights
        $availRes = $this->actingAs($this->admin)->getJson(route('appointments.availableStaff', [
            'services' => ['Root highlights', 'Decide in Salon'],
            'service_durations' => [60, 60],
            'appointment_datetime' => $visitDay->format('Y-m-d\TH:i'),
            'branch' => 'wakrah',
            'include_all' => 1,
            'per_service' => 1,
            'exclude_appointment_id' => $mixed->id,
        ]));
        $availRes->assertOk();
        $slot0Babita = collect($availRes->json('per_service.0.staff'))->firstWhere('id', $this->babita->id);
        $slot1Babita = collect($availRes->json('per_service.1.staff'))->firstWhere('id', $this->babita->id);
        $this->assertFalse($slot0Babita['available']);
        $this->assertSame('missing_skill', $slot0Babita['reason_code']);
        $this->assertTrue($slot1Babita['available']);

        // Edit Booking (PUT /appointments/{id}) can reassign combo_package_staff to Mithu while keeping Root highlights on Anita
        $updateRes = $this->actingAs($this->admin)->putJson(route('appointments.update', $mixed->id), [
            'customer_name' => 'Nishika',
            'phone' => '+97455990011',
            'branch' => 'wakrah',
            'status' => 'pending',
            'appointment_datetime' => $visitDay->format('Y-m-d\TH:i'),
            'service_name' => ['Root highlights'],
            'service_line_staff' => [$rootLine->id => $this->anita->id],
            'combo_package_staff' => [$comboPkg->id => $this->mithu->id],
            'combo_packages' => [[
                'client_package_id' => $comboPkg->id,
                'today_service_ids' => [],
                'pending_service_ids' => [],
            ]],
        ]);
        $updateRes->assertOk()->assertJsonPath('success', true);

        $rootLine->refresh();
        $comboPkg->refresh();
        $this->assertSame($this->anita->id, (int) $rootLine->staff_id);
        $this->assertSame($this->mithu->id, (int) $comboPkg->hold_staff_id);
    }

    public function test_dragging_decide_in_salon_combo_slice_still_enforces_real_target_staff_conflicts_and_off_shift(): void
    {
        $visitDay = Carbon::parse('2026-12-19 11:00:00', 'Asia/Qatar');
        $dateStr = $visitDay->toDateString();

        $mixed = $this->createMixedBooking($visitDay, 'Nishika ConflictCheck', '+97455990022');
        $comboPkg = $mixed->clientPackages->firstOrFail();

        // Book another customer on Babita at 13:00-14:00
        $this->actingAs($this->admin)->postJson(route('appointments.store'), [
            'booking_agent_id' => 'salon_staff',
            'customer_name' => 'Rana Busy',
            'phone' => '+97455990033',
            'appointment_datetime' => $visitDay->copy()->setTime(13, 0)->format('Y-m-d\TH:i'),
            'branch' => 'wakrah',
            'staff_id' => $this->babita->id,
            'decide_in_salon' => true,
        ])->assertCreated();

        // Put Mithu on full-day time off
        StaffTimeOff::create([
            'staff_id' => $this->mithu->id,
            'start_date' => $dateStr,
            'end_date' => $dateStr,
            'reason' => 'Day Off',
        ]);

        // 1. Dragging onto Babita at 13:00 -> blocked by real staff_busy conflict
        $busyRes = $this->actingAs($this->admin)->patchJson(route('appointments.reschedule', $mixed->id), [
            'appointment_datetime' => $visitDay->copy()->setTime(13, 0)->format('Y-m-d\TH:i'),
            'staff_id' => $this->babita->id,
            'branch' => 'wakrah',
            'client_package_id' => $comboPkg->id,
        ]);
        $busyRes->assertStatus(422)->assertJsonPath('reason', 'staff_busy');

        // 2. Dragging onto Mithu (off shift) -> blocked by staff_off
        $offRes = $this->actingAs($this->admin)->patchJson(route('appointments.reschedule', $mixed->id), [
            'appointment_datetime' => $visitDay->copy()->setTime(14, 0)->format('Y-m-d\TH:i'),
            'staff_id' => $this->mithu->id,
            'branch' => 'wakrah',
            'client_package_id' => $comboPkg->id,
        ]);
        $offRes->assertStatus(422)->assertJsonPath('reason', 'staff_off');

        // Confirm DB untouched after rejections
        $comboPkg->refresh();
        $this->assertSame($this->anita->id, (int) $comboPkg->hold_staff_id);

        // 3. Authorized admin override still works when force_assign = true
        $overrideRes = $this->actingAs($this->admin)->patchJson(route('appointments.reschedule', $mixed->id), [
            'appointment_datetime' => $visitDay->copy()->setTime(14, 0)->format('Y-m-d\TH:i'),
            'staff_id' => $this->mithu->id,
            'branch' => 'wakrah',
            'client_package_id' => $comboPkg->id,
            'force_assign' => true,
        ]);
        $overrideRes->assertOk()->assertJsonPath('success', true);
        $comboPkg->refresh();
        $this->assertSame($this->mithu->id, (int) $comboPkg->hold_staff_id);
    }

    public function test_standalone_decide_in_salon_combo_drag_and_drop_has_zero_regression(): void
    {
        $visitDay = Carbon::parse('2026-12-20 11:00:00', 'Asia/Qatar');

        $res = $this->actingAs($this->admin)->postJson(route('appointments.store'), [
            'booking_agent_id' => 'salon_staff',
            'customer_name' => 'Amina StandaloneCombo',
            'phone' => '+97455990044',
            'appointment_datetime' => $visitDay->format('Y-m-d\TH:i'),
            'branch' => 'wakrah',
            'staff_id' => $this->anita->id,
            'packages' => [[
                'combo_id' => $this->luxury4Combo->id,
                'immediate_service_ids' => [],
                'pending_service_ids' => [],
            ]],
        ]);
        $res->assertCreated();

        $appt = Appointment::with('clientPackages')->findOrFail($res->json('appointment.id'));
        $pkg = $appt->clientPackages->firstOrFail();

        // Drag standalone combo from Anita (11:00) to Babita (14:00)
        $dragRes = $this->actingAs($this->admin)->patchJson(route('appointments.reschedule', $appt->id), [
            'appointment_datetime' => $visitDay->copy()->setTime(14, 0)->format('Y-m-d\TH:i'),
            'staff_id' => $this->babita->id,
            'branch' => 'wakrah',
            'client_package_id' => $pkg->id,
        ]);

        $dragRes->assertOk()->assertJsonPath('success', true);

        $appt->refresh();
        $pkg->refresh();

        $this->assertSame($this->babita->id, (int) $appt->staff_id);
        $this->assertSame('14:00', Carbon::parse($appt->appointment_datetime)->format('H:i'));
        $this->assertSame($this->babita->id, (int) $pkg->hold_staff_id);
        $this->assertSame('14:00', Carbon::parse($pkg->hold_start_time)->format('H:i'));
    }
}
