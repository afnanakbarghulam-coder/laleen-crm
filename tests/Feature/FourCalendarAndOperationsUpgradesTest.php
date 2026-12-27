<?php

namespace Tests\Feature;

use App\Http\Controllers\Kpi\AdsConversionController;
use App\Models\AdCampaignMetric;
use App\Models\AdLeadEntry;
use App\Models\Appointment;
use App\Models\AppointmentService;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Service;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class FourCalendarAndOperationsUpgradesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Staff $airportStaffA;
    private Staff $airportStaffB;
    private Staff $wakrahStaffA;
    private Staff $wakrahStaffB;
    private Service $haircut;
    private Service $blowdry;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->airportStaffA = Staff::create([
            'name' => 'Aisha Airport',
            'branch' => 'old_airport',
            'availability_status' => 'present',
            'bookable' => true,
        ]);

        $this->airportStaffB = Staff::create([
            'name' => 'Sara Airport',
            'branch' => 'old_airport',
            'availability_status' => 'present',
            'bookable' => true,
        ]);

        $this->wakrahStaffA = Staff::create([
            'name' => 'Layla Wakrah',
            'branch' => 'wakrah',
            'availability_status' => 'present',
            'bookable' => true,
        ]);

        $this->wakrahStaffB = Staff::create([
            'name' => 'Mona Wakrah',
            'branch' => 'wakrah',
            'availability_status' => 'present',
            'bookable' => true,
        ]);

        $this->haircut = Service::create([
            'name' => 'Haircut',
            'category' => 'Hair',
            'price' => 80.00,
            'duration' => 30,
        ]);

        $this->blowdry = Service::create([
            'name' => 'Signature Blowdry',
            'category' => 'Hair',
            'price' => 120.00,
            'duration' => 45,
        ]);

        $allStaffIds = [
            $this->airportStaffA->id,
            $this->airportStaffB->id,
            $this->wakrahStaffA->id,
            $this->wakrahStaffB->id,
        ];
        $this->haircut->staff()->sync($allStaffIds);
        $this->blowdry->staff()->sync($allStaffIds);
    }

    private function nextOpenWeekday(): Carbon
    {
        $day = Carbon::tomorrow()->setTime(13, 0, 0);
        if ($day->isFriday()) {
            $day->addDay();
        }

        return $day;
    }

    /* =========================================================================
     * 1. DUPLICATE SERVICES ON ONE APPOINTMENT (3 x Haircut = 240.00 QAR)
     * ========================================================================= */

    public function test_can_create_edit_drag_delete_and_checkout_three_duplicate_haircuts_on_one_appointment(): void
    {
        $slot = $this->nextOpenWeekday();
        $dateStr = $slot->toDateString();

        // A. Create 3 x Haircut sequentially on the SAME staff member (zero false self-conflict)
        $createRes = $this->actingAs($this->admin)->postJson(route('appointments.store'), [
            'booking_agent_id' => 'salon_staff',
            'customer_name' => 'Group Booking Trio',
            'phone' => '+97455123401',
            'appointment_datetime' => "{$dateStr}T13:00",
            'branch' => 'old_airport',
            'service_id' => [$this->haircut->id, $this->haircut->id, $this->haircut->id],
            'service_name' => ['Haircut', 'Haircut', 'Haircut'],
            'service_price' => [80, 80, 80],
            'service_staff' => [$this->airportStaffA->id, $this->airportStaffA->id, $this->airportStaffA->id],
            'service_sort_order' => [0, 1, 2],
            'service_is_parallel' => [0, 0, 0],
            'price' => 240,
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('success', true);
        $this->assertEquals(240.00, (float) $createRes->json('appointment.price'));

        $appt = Appointment::findOrFail($createRes->json('appointment.id'));
        $lines = $appt->appointmentServices()->orderBy('sort_order')->orderBy('id')->get();
        $this->assertCount(3, $lines);
        $this->assertEquals(240.00, (float) $appt->price);

        // Chained sequentially back-to-back: 13:00-13:30, 13:30-14:00, 14:00-14:30
        $this->assertSame('13:00', $lines[0]->start_time->format('H:i'));
        $this->assertSame('13:30', $lines[1]->start_time->format('H:i'));
        $this->assertSame('14:00', $lines[2]->start_time->format('H:i'));
        $this->assertSame(90, $appt->visit_span_minutes);

        $pivotId1 = $lines[0]->id;
        $pivotId2 = $lines[1]->id;
        $pivotId3 = $lines[2]->id;

        // B. Drag-and-drop ONLY Haircut #2 (pivotId2) to airportStaffB at 13:00 (concurrent with Haircut #1 on A!)
        $dragRes = $this->actingAs($this->admin)->patchJson(route('appointments.reschedule', $appt), [
            'appointment_datetime' => "{$dateStr}T13:00",
            'staff_id' => $this->airportStaffB->id,
            'branch' => 'old_airport',
            'appointment_service_id' => $pivotId2,
        ]);
        $dragRes->assertOk()->assertJsonPath('success', true);

        $line1Fresh = AppointmentService::findOrFail($pivotId1);
        $line2Fresh = AppointmentService::findOrFail($pivotId2);
        $line3Fresh = AppointmentService::findOrFail($pivotId3);

        // Haircut #1 and #3 remain untouched on airportStaffA; only Haircut #2 moved to airportStaffB at 13:00
        $this->assertSame($this->airportStaffA->id, (int) $line1Fresh->staff_id);
        $this->assertSame('13:00', $line1Fresh->start_time->format('H:i'));
        $this->assertSame($this->airportStaffB->id, (int) $line2Fresh->staff_id);
        $this->assertSame('13:00', $line2Fresh->start_time->format('H:i'));
        $this->assertSame($this->airportStaffA->id, (int) $line3Fresh->staff_id);
        $this->assertSame('14:00', $line3Fresh->start_time->format('H:i'));

        // Calendar day data renders all 3 slices with their unique appointment_service_id values
        $calData = $this->actingAs($this->admin)->getJson(route('appointments.calendar_data', [
            'view' => 'day',
            'date' => $dateStr,
            'branch' => 'old_airport',
        ]));
        $calData->assertOk();
        $staffASlices = $calData->json("appointments.{$this->airportStaffA->id}") ?? [];
        $staffBSlices = $calData->json("appointments.{$this->airportStaffB->id}") ?? [];
        $this->assertCount(2, $staffASlices);
        $this->assertCount(1, $staffBSlices);
        $this->assertSame($pivotId2, (int) $staffBSlices[0]['appointment_service_id']);

        // C. Full-edit update keyed by pivot_id: discount Haircut #2 to 60 QAR, keep #1 & #2 pivot IDs, remove #3
        $editRes = $this->actingAs($this->admin)->putJson(route('appointments.fullUpdate', $appt), [
            'booking_agent_id' => 'salon_staff',
            'customer_name' => 'Group Booking Trio',
            'phone' => '+97455123401',
            'appointment_datetime' => "{$dateStr}T13:00",
            'branch' => 'old_airport',
            'service_line_id' => [$pivotId1, $pivotId2],
            'service_id' => [$this->haircut->id, $this->haircut->id],
            'service_name' => ['Haircut', 'Haircut'],
            'service_price' => [80, 60],
            'service_discount_type' => ['', 'fixed'],
            'service_discount_value' => [0, 20],
            'service_discount_reason' => ['', 'Group discount'],
            'service_staff' => [$this->airportStaffA->id, $this->airportStaffB->id],
            'service_sort_order' => [0, 1],
            'service_is_parallel' => [0, 1],
            'price' => 140,
        ]);
        $editRes->assertOk()->assertJsonPath('success', true);
        $this->assertEquals(140.00, (float) $editRes->json('appointment.price'));

        $afterEditLines = $appt->fresh()->appointmentServices()->orderBy('sort_order')->get();
        $this->assertCount(2, $afterEditLines);
        $this->assertSame([$pivotId1, $pivotId2], $afterEditLines->pluck('id')->all());
        $this->assertNull(AppointmentService::find($pivotId3));
        $this->assertEquals(80.00, (float) $afterEditLines[0]->final_price);
        $this->assertEquals(60.00, (float) $afterEditLines[1]->final_price);

        // D. Drawer "+ Add service" adds a 3rd Haircut (80 QAR -> total 220 QAR)
        $addRes = $this->actingAs($this->admin)->postJson(route('appointments.services.store', $appt), [
            'service_id' => $this->haircut->id,
            'staff_id' => $this->airportStaffA->id,
        ]);
        $addRes->assertOk()->assertJsonPath('success', true);

        $appt->refresh();
        $this->assertCount(3, $appt->appointmentServices);
        $this->assertEquals(220.00, (float) $appt->price);

        // E. Checkout sums all 3 duplicate Haircut rows without deduplicating by service_id (80 + 60 + 80 = 220.00)
        $payRes = $this->actingAs($this->admin)->post(route('appointments.revenue.storePayment', $appt), [
            'payments' => ['cash' => 220.00],
        ]);
        $payRes->assertRedirect(route('appointments.revenue.index'));

        $sale = Sale::where('appointment_id', $appt->id)->firstOrFail();
        $this->assertEquals(220.00, (float) $sale->services_total);
        $this->assertEquals(220.00, (float) $sale->total_amount);
        $this->assertSame(3, SaleItem::where('sale_id', $sale->id)->where('type', 'service')->count());
    }

    public function test_deleting_one_duplicate_service_row_in_drawer_preserves_remaining_duplicates(): void
    {
        $slot = $this->nextOpenWeekday();
        $dateStr = $slot->toDateString();

        $createRes = $this->actingAs($this->admin)->postJson(route('appointments.store'), [
            'booking_agent_id' => 'salon_staff',
            'customer_name' => 'Duplicate Delete Test',
            'phone' => '+97455123402',
            'appointment_datetime' => "{$dateStr}T15:00",
            'branch' => 'old_airport',
            'service_name' => ['Haircut', 'Haircut', 'Haircut'],
            'service_price' => [80, 80, 80],
            'service_staff' => [$this->airportStaffA->id, $this->airportStaffA->id, $this->airportStaffA->id],
            'price' => 240,
        ]);
        $createRes->assertStatus(201);

        $appt = Appointment::findOrFail($createRes->json('appointment.id'));
        $lines = $appt->appointmentServices()->orderBy('id')->get();
        $this->assertCount(3, $lines);

        // Delete ONLY row #2
        $delRes = $this->actingAs($this->admin)->deleteJson(route('appointments.services.destroy', [$appt, $lines[1]]));
        $delRes->assertOk()->assertJsonPath('success', true);

        $remaining = $appt->fresh()->appointmentServices()->orderBy('id')->get();
        $this->assertCount(2, $remaining);
        $this->assertSame([$lines[0]->id, $lines[2]->id], $remaining->pluck('id')->all());
        $this->assertEquals(160.00, (float) $appt->fresh()->price);
    }

    /* =========================================================================
     * 2. QUICK ACTIONS RESCHEDULE — BRANCH SWITCH (OLD AIRPORT -> AL WAKRAH)
     * ========================================================================= */

    public function test_quick_actions_reschedule_switches_branch_and_reassigns_all_slices_without_cross_branch_leaks(): void
    {
        $slot = $this->nextOpenWeekday();
        $dateStr = $slot->toDateString();

        // Multi-service booking in Old Airport split across 2 Old Airport specialists running in parallel
        $createRes = $this->actingAs($this->admin)->postJson(route('appointments.store'), [
            'booking_agent_id' => 'salon_staff',
            'customer_name' => 'Noora Branch Switch',
            'phone' => '+97455987654',
            'appointment_datetime' => "{$dateStr}T13:00",
            'branch' => 'old_airport',
            'service_name' => ['Haircut', 'Signature Blowdry'],
            'service_price' => [80, 120],
            'service_staff' => [$this->airportStaffA->id, $this->airportStaffB->id],
            'service_sort_order' => [0, 1],
            'service_is_parallel' => [0, 1],
            'price' => 200,
        ]);
        $createRes->assertStatus(201);
        $appt = Appointment::findOrFail($createRes->json('appointment.id'));

        // Verify availableStaff for target branch 'wakrah' returns ONLY Wakrah staff
        $availRes = $this->actingAs($this->admin)->getJson(route('appointments.availableStaff', [
            'branch' => 'wakrah',
            'appointment_datetime' => "{$dateStr}T16:00",
            'services' => ['Haircut', 'Signature Blowdry'],
            'exclude_appointment_id' => $appt->id,
            'include_all' => 1,
        ]));
        $availRes->assertOk();
        $returnedNames = array_column($availRes->json('staff') ?? [], 'name');
        $this->assertContains('Layla Wakrah', $returnedNames);
        $this->assertContains('Mona Wakrah', $returnedNames);
        $this->assertNotContains('Aisha Airport', $returnedNames);
        $this->assertNotContains('Sara Airport', $returnedNames);

        // Reject cross-branch mismatch: Old Airport specialist on Al Wakrah branch
        $badStaffRes = $this->actingAs($this->admin)->patchJson(route('appointments.reschedule', $appt), [
            'appointment_datetime' => "{$dateStr}T16:00",
            'branch_id' => 'wakrah',
            'staff_id' => $this->airportStaffA->id,
        ]);
        $badStaffRes->assertStatus(422)
            ->assertJsonPath('reason', 'cross_branch');

        // Reject invalid branch_id
        $badBranchRes = $this->actingAs($this->admin)->patchJson(route('appointments.reschedule', $appt), [
            'appointment_datetime' => "{$dateStr}T16:00",
            'branch_id' => 'nonexistent_branch',
            'staff_id' => $this->wakrahStaffA->id,
        ]);
        $badBranchRes->assertStatus(422);

        // Valid reschedule from Old Airport -> Al Wakrah via `branch_id`
        $reschedRes = $this->actingAs($this->admin)->patchJson(route('appointments.reschedule', $appt), [
            'appointment_datetime' => "{$dateStr}T16:00",
            'branch_id' => 'wakrah',
            'staff_id' => $this->wakrahStaffA->id,
        ]);
        $reschedRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('branch_changed', true)
            ->assertJsonPath('appointment.branch', 'wakrah')
            ->assertJsonPath('appointment.branch_label', 'Al Wakrah');
        $this->assertStringContainsString('Rescheduled to Al Wakrah', (string) $reschedRes->json('message'));

        $appt->refresh();
        $this->assertSame('wakrah', $appt->branch);
        $this->assertSame($this->wakrahStaffA->id, (int) $appt->staff_id);

        // ALL service slices moved cleanly to Layla Wakrah and chained sequentially (zero orphaned Old Airport staff!)
        $reassignedLines = $appt->appointmentServices()->orderBy('sort_order')->get();
        $this->assertCount(2, $reassignedLines);
        foreach ($reassignedLines as $line) {
            $this->assertSame($this->wakrahStaffA->id, (int) $line->staff_id);
            $this->assertFalse((bool) $line->is_parallel);
        }
        $this->assertSame('16:00', $reassignedLines[0]->start_time->format('H:i'));
        $this->assertSame('16:30', $reassignedLines[1]->start_time->format('H:i'));

        // Old Airport calendar no longer shows the booking; Al Wakrah calendar shows it cleanly
        $oldCal = $this->actingAs($this->admin)->getJson(route('appointments.calendar_data', [
            'view' => 'day',
            'date' => $dateStr,
            'branch' => 'old_airport',
        ]));
        $oldCal->assertOk();
        $this->assertEmpty($oldCal->json("appointments.{$this->airportStaffA->id}") ?? []);
        $this->assertEmpty($oldCal->json("appointments.{$this->airportStaffB->id}") ?? []);

        $newCal = $this->actingAs($this->admin)->getJson(route('appointments.calendar_data', [
            'view' => 'day',
            'date' => $dateStr,
            'branch' => 'wakrah',
        ]));
        $newCal->assertOk();
        $this->assertCount(2, $newCal->json("appointments.{$this->wakrahStaffA->id}") ?? []);
    }

    /* =========================================================================
     * 3. ENHANCED CALENDAR BOOKING SEARCH (CROSS-BRANCH, NORMALIZED PHONE, ORDERING)
     * ========================================================================= */

    public function test_calendar_search_finds_bookings_by_name_normalized_phone_id_and_orders_upcoming_first(): void
    {
        $pastDay = Carbon::yesterday()->setTime(14, 0, 0);
        if ($pastDay->isFriday()) {
            $pastDay->subDay();
        }
        $futureDay1 = Carbon::today()->addDays(2)->setTime(15, 0, 0);
        if ($futureDay1->isFriday()) {
            $futureDay1->addDay();
        }
        $futureDay2 = $futureDay1->copy()->addDays(3)->setTime(11, 0, 0);
        if ($futureDay2->isFriday()) {
            $futureDay2->addDay();
        }

        // Past booking in Old Airport
        $pastAppt = Appointment::create([
            'customer_name' => 'Amira Al-Mansoor',
            'phone' => '+97455889900',
            'appointment_datetime' => $pastDay,
            'booking_date' => $pastDay->toDateString(),
            'start_time' => $pastDay->format('H:i:s'),
            'branch' => 'old_airport',
            'staff_id' => $this->airportStaffA->id,
            'service_name' => 'Haircut',
            'price' => 80,
            'status' => 'completed',
        ]);

        // Upcoming scheduled booking in Al Wakrah
        $upcomingWakrah = Appointment::create([
            'customer_name' => 'Amira Al-Mansoor',
            'phone' => '+97455889900',
            'appointment_datetime' => $futureDay1,
            'booking_date' => $futureDay1->toDateString(),
            'start_time' => $futureDay1->format('H:i:s'),
            'branch' => 'wakrah',
            'staff_id' => $this->wakrahStaffA->id,
            'service_name' => 'Signature Blowdry',
            'price' => 120,
            'status' => 'pending',
        ]);
        AppointmentService::create([
            'appointment_id' => $upcomingWakrah->id,
            'service_id' => $this->blowdry->id,
            'staff_id' => $this->wakrahStaffA->id,
            'name' => 'Signature Blowdry',
            'price' => 120,
            'original_price' => 120,
            'duration' => 45,
            'start_time' => $futureDay1,
            'sort_order' => 0,
        ]);

        // Later upcoming unscheduled booking in Old Airport
        $unschedAppt = Appointment::create([
            'customer_name' => 'Amira Al-Mansoor',
            'phone' => '+97455889900',
            'appointment_datetime' => $futureDay2->copy()->startOfDay(),
            'booking_date' => $futureDay2->toDateString(),
            'start_time' => null,
            'branch' => 'old_airport',
            'staff_id' => null,
            'service_name' => 'Haircut',
            'price' => 80,
            'status' => 'pending',
        ]);

        // 1. Search by partial case-insensitive name -> upcoming chronological first, past last
        $nameRes = $this->actingAs($this->admin)->getJson(route('appointments.calendar_search', ['q' => 'amira al']));
        $nameRes->assertOk();
        $results = $nameRes->json('results');
        $this->assertCount(3, $results);
        $this->assertSame($upcomingWakrah->id, $results[0]['appointment_id']);
        $this->assertSame('wakrah', $results[0]['branch_id']);
        $this->assertSame('Al Wakrah', $results[0]['branch_name']);
        $this->assertSame($futureDay1->toDateString(), $results[0]['date']);
        $this->assertSame('15:00', $results[0]['start_time']);
        $this->assertSame('15:45', $results[0]['end_time']);
        $this->assertFalse($results[0]['is_unscheduled']);
        $this->assertSame($this->wakrahStaffA->id, $results[0]['primary_staff_id']);
        $this->assertSame('Layla Wakrah', $results[0]['primary_staff_name']);
        $this->assertSame('Signature Blowdry', $results[0]['service_summary']);

        $this->assertSame($unschedAppt->id, $results[1]['appointment_id']);
        $this->assertTrue($results[1]['is_unscheduled']);
        $this->assertSame($pastAppt->id, $results[2]['appointment_id']);

        // 2. Search by formatted phone with spaces, hyphens, and +974 prefix
        $phoneRes1 = $this->actingAs($this->admin)->getJson(route('appointments.calendar_search', ['q' => '+974 5588-9900']));
        $phoneRes1->assertOk()->assertJsonCount(3, 'results');

        // 3. Search by local 8 digits without country code
        $phoneRes2 = $this->actingAs($this->admin)->getJson(route('appointments.calendar_search', ['q' => '5588 9900']));
        $phoneRes2->assertOk()->assertJsonCount(3, 'results');

        // 4. Search by booking ID
        $idRes = $this->actingAs($this->admin)->getJson(route('appointments.calendar_search', ['q' => (string) $upcomingWakrah->id]));
        $idRes->assertOk();
        $this->assertContains($upcomingWakrah->id, array_column($idRes->json('results'), 'appointment_id'));

        // 5. No matches returns empty results cleanly
        $emptyRes = $this->actingAs($this->admin)->getJson(route('appointments.calendar_search', ['q' => 'NonExistentClientXYZ999']));
        $emptyRes->assertOk()->assertJsonCount(0, 'results');
    }

    /* =========================================================================
     * 4. OPERATIONS PROFITABILITY & RETURN — 800 QAR MARKETING FEE
     * ========================================================================= */

    public function test_operations_profitability_and_return_uses_800_qar_marketing_fee_for_all_metrics_and_ui(): void
    {
        $this->assertEquals(800.00, AdsConversionController::FIXED_MARKETING_FEE_QAR);

        AdCampaignMetric::mergeAndUpsert([
            'workspace' => 'salon',
            'region' => 'qa',
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-20',
            'account_currency' => 'QAR',
            'local_currency' => 'QAR',
            'fx_rate_to_local' => 1.0000,
        ], [
            'campaign_name' => 'December Salon Growth',
            'amount_spent' => 1200.00,
        ], $this->admin->id);

        AdLeadEntry::create([
            'date' => '2026-12-10',
            'customer_name' => 'Hessa Al-Kuwari',
            'phone' => '+97455119922',
            'category' => 'Hair Treatment',
            'branch' => 'old_airport',
            'ticket_amount' => 5000.00,
            'created_by' => $this->admin->id,
        ]);

        $res = $this->actingAs($this->admin)->get(route('kpi.ads.index', [
            'tab' => 'analytics',
            'analytics_from' => '2026-12-01',
            'analytics_to' => '2026-12-20',
        ]));

        $res->assertOk()
            ->assertSee('All-In (+800 QAR Fee)')
            ->assertSee('Marketing Fee:')
            ->assertSee('800.00 QAR')
            ->assertSee('2,000.00')
            ->assertSee('+3,000.00')
            ->assertSee('4.17x')
            ->assertSee('+150.0%')
            ->assertDontSee('1,530');

        $fin = $res->viewData('analyticsFinancials');
        $this->assertEquals(5000.00, $fin['ad_revenue_qar']);
        $this->assertEquals(1200.00, $fin['ad_spend_qar']);
        $this->assertEquals(800.00, $fin['marketing_fee_qar']);
        $this->assertEquals(2000.00, $fin['total_marketing_cost_qar']);
        $this->assertEquals(3000.00, $fin['net_profit_qar']);
        $this->assertEquals(4.17, $fin['roas']);
        $this->assertEquals(150.0, $fin['roi_percent']);
    }
}
