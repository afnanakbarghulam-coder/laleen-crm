<?php

namespace Tests\Feature;

use App\Models\AgentShiftLog;
use App\Models\Appointment;
use App\Models\Service;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CalendarCrossMonthAndAgentScorecardTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected User $salesCoordinator;
    protected User $zoya;
    protected User $areeba;
    protected Staff $stylist;
    protected Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Admin Manager',
            'role' => 'admin',
            'email' => 'admin-cal-kpi@laleen.test',
            'is_active' => true,
        ]);

        $this->salesCoordinator = User::factory()->create([
            'name' => 'Laden Coordinator',
            'role' => 'sales_coordinator',
            'email' => 'coordinator@laleen.test',
            'is_active' => true,
            'permissions' => User::ROLE_PERMISSION_PRESETS['sales_coordinator'],
        ]);

        $this->zoya = User::factory()->create([
            'name' => 'Zoya Ali',
            'role' => 'agent',
            'email' => 'zoya-test@laleen.test',
            'is_active' => true,
            'permissions' => User::ROLE_PERMISSION_PRESETS['agent'],
        ]);

        $this->areeba = User::factory()->create([
            'name' => 'Areeba Khan',
            'role' => 'agent',
            'email' => 'areeba-test@laleen.test',
            'is_active' => true,
            'permissions' => User::ROLE_PERMISSION_PRESETS['agent'],
        ]);

        $this->service = Service::create([
            'name' => 'Luxury Blowdry',
            'category' => 'Hair',
            'price' => 150,
            'duration' => 60,
        ]);

        $this->stylist = Staff::create([
            'name' => 'Jannat Stylist',
            'first_name' => 'Jannat',
            'branch' => 'old_airport',
            'bookable' => true,
            'availability_status' => 'available',
            'working_hours' => [
                'start' => '09:00',
                'end' => '21:00',
            ],
        ]);
        $this->stylist->services()->sync([$this->service->id]);
    }

    public function test_enhanced_calendar_navigates_across_month_and_year_boundaries_with_clean_7_col_grid(): void
    {
        $decAppt = Appointment::create([
            'customer_name' => 'December Guest',
            'phone' => '+97455101010',
            'service_name' => $this->service->name,
            'appointment_datetime' => '2026-12-18 11:00:00',
            'booking_date' => '2026-12-18',
            'start_time' => '11:00:00',
            'duration' => 60,
            'staff_id' => $this->stylist->id,
            'branch' => 'old_airport',
            'status' => 'pending',
            'price' => 150,
        ]);

        $janAppt = Appointment::create([
            'customer_name' => 'January 2027 Guest',
            'phone' => '+97455202020',
            'service_name' => $this->service->name,
            'appointment_datetime' => '2027-01-15 13:00:00',
            'booking_date' => '2027-01-15',
            'start_time' => '13:00:00',
            'duration' => 60,
            'staff_id' => $this->stylist->id,
            'branch' => 'old_airport',
            'status' => 'pending',
            'price' => 150,
        ]);

        // December 2026 Month View -> clean Sun–Sat multiple of 7
        $decRes = $this->actingAs($this->admin)
            ->getJson(route('appointments.calendar_data', [
                'view' => 'month',
                'date' => '2026-12-01',
                'branch' => 'old_airport',
            ]))
            ->assertOk();

        $decRes->assertJsonPath('month_label', 'December 2026');
        $decDays = $decRes->json('days');
        $this->assertSame(0, count($decDays) % 7);
        $this->assertSame('2026-11-29', $decDays[0]['date']); // Sunday
        $this->assertSame('2027-01-02', $decDays[count($decDays) - 1]['date']); // Saturday
        $this->assertSame($decAppt->id, $decRes->json('appointments.2026-12-18.0.id'));

        // January 2027 Month View -> clean Sun–Sat crossing year boundary
        $janRes = $this->actingAs($this->admin)
            ->getJson(route('appointments.calendar_data', [
                'view' => 'month',
                'date' => '2027-01-01',
                'branch' => 'old_airport',
            ]))
            ->assertOk();

        $janRes->assertJsonPath('month_label', 'January 2027');
        $janDays = $janRes->json('days');
        $this->assertSame(0, count($janDays) % 7);
        $this->assertSame('2026-12-27', $janDays[0]['date']); // Sunday
        $this->assertSame('2027-02-06', $janDays[count($janDays) - 1]['date']); // Saturday
        $this->assertSame($janAppt->id, $janRes->json('appointments.2027-01-15.0.id'));

        // Calendar and Bookings pages render the Month/Year Jump Popover and shared Date Picker hook
        $calHtml = $this->actingAs($this->admin)
            ->get(route('appointments.calendar'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('id="calMonthJumpPopover"', $calHtml);
        $this->assertStringContainsString("LaleenDatePicker.attach('drawerRescheduleDate')", $calHtml);
        $this->assertStringContainsString("LaleenDatePicker.attach('bookDateInput')", $calHtml);

        $bookingsHtml = $this->actingAs($this->admin)
            ->get(route('appointments.index'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString("LaleenDatePicker.attach('editDate')", $bookingsHtml);
    }

    public function test_rescheduling_appointment_across_months_and_year_persists_and_updates_availability(): void
    {
        $appt = Appointment::create([
            'customer_name' => 'Cross-Year Client',
            'phone' => '+97455303030',
            'service_name' => $this->service->name,
            'appointment_datetime' => '2026-12-15 11:00:00',
            'booking_date' => '2026-12-15',
            'start_time' => '11:00:00',
            'duration' => 60,
            'staff_id' => $this->stylist->id,
            'branch' => 'old_airport',
            'status' => 'pending',
            'price' => 150,
        ]);

        // Reschedule from Dec 2026 -> Feb 2027
        $this->actingAs($this->admin)
            ->patchJson(route('appointments.reschedule', $appt), [
                'appointment_datetime' => '2027-02-10T14:00',
                'staff_id' => $this->stylist->id,
                'branch' => 'old_airport',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $appt->refresh();
        $this->assertSame('2027-02-10', Carbon::parse($appt->appointment_datetime)->format('Y-m-d'));
        $this->assertSame('14:00', Carbon::parse($appt->appointment_datetime)->format('H:i'));

        // Live availability check on 2027-02-10T14:00 flags stylist busy for another booking...
        $busyRes = $this->actingAs($this->admin)
            ->getJson(route('appointments.availableStaff', [
                'appointment_datetime' => '2027-02-10T14:00',
                'branch' => 'old_airport',
                'services' => [$this->service->name],
                'include_all' => 1,
            ]))
            ->assertOk();
        $stylistMeta = collect($busyRes->json('staff'))->firstWhere('id', $this->stylist->id);
        $this->assertNotNull($stylistMeta);
        $this->assertFalse((bool) $stylistMeta['available']);

        // ...and marks stylist available when excluding the appointment currently being edited/rescheduled
        $selfExcludedRes = $this->actingAs($this->admin)
            ->getJson(route('appointments.availableStaff', [
                'appointment_datetime' => '2027-02-10T14:00',
                'branch' => 'old_airport',
                'services' => [$this->service->name],
                'include_all' => 1,
                'exclude_appointment_id' => $appt->id,
            ]))
            ->assertOk();
        $selfStylistMeta = collect($selfExcludedRes->json('staff'))->firstWhere('id', $this->stylist->id);
        $this->assertTrue((bool) $selfStylistMeta['available']);

        // February 2027 Month View contains the moved appointment; Dec 2026 no longer does
        $febRes = $this->actingAs($this->admin)
            ->getJson(route('appointments.calendar_data', [
                'view' => 'month',
                'date' => '2027-02-01',
                'branch' => 'old_airport',
            ]))
            ->assertOk();
        $this->assertSame($appt->id, $febRes->json('appointments.2027-02-10.0.id'));

        $decRes = $this->actingAs($this->admin)
            ->getJson(route('appointments.calendar_data', [
                'view' => 'month',
                'date' => '2026-12-01',
                'branch' => 'old_airport',
            ]))
            ->assertOk();
        $this->assertEmpty($decRes->json('appointments.2026-12-15'));
    }

    public function test_agent_scorecard_deep_link_and_day_by_day_bookings_ledger_match_kpi_dashboard(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-11 12:00:00', 'Asia/Qatar'));

        try {
            // Seed 14 confirmed bookings created by Zoya on Dec 1 (hits 13/day target)
            for ($i = 1; $i <= 14; $i++) {
                $appt = Appointment::create([
                    'customer_name' => "Dec1 Client {$i}",
                    'phone' => '+9745541' . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                    'service_name' => $this->service->name,
                    'appointment_datetime' => Carbon::parse('2026-12-12 10:00:00', 'Asia/Qatar'),
                    'booking_date' => '2026-12-12',
                    'start_time' => '10:00:00',
                    'staff_id' => $this->stylist->id,
                    'branch' => 'old_airport',
                    'booking_agent_id' => $this->zoya->id,
                    'created_by' => $this->zoya->id,
                    'status' => 'pending',
                    'price' => 150,
                ]);
                $appt->forceFill(['created_at' => Carbon::parse('2026-12-01 10:30:00', 'Asia/Qatar')])->saveQuietly();
            }

            // Seed 2 regular + 1 pending-time + 1 cancelled booking on Dec 3 (3 counted, cancelled excluded!)
            for ($j = 1; $j <= 2; $j++) {
                $a = Appointment::create([
                    'customer_name' => "Dec3 Client {$j}",
                    'phone' => '+9745542' . str_pad((string) $j, 4, '0', STR_PAD_LEFT),
                    'service_name' => $this->service->name,
                    'appointment_datetime' => Carbon::parse('2026-12-13 11:00:00', 'Asia/Qatar'),
                    'booking_date' => '2026-12-13',
                    'start_time' => '11:00:00',
                    'staff_id' => $this->stylist->id,
                    'branch' => 'old_airport',
                    'booking_agent_id' => $this->zoya->id,
                    'created_by' => $this->zoya->id,
                    'status' => 'pending',
                    'price' => 150,
                ]);
                $a->forceFill(['created_at' => Carbon::parse('2026-12-03 13:00:00', 'Asia/Qatar')])->saveQuietly();
            }

            $pendingTimeAppt = Appointment::create([
                'customer_name' => 'Dec3 Pending Time Client',
                'phone' => '+97455429991',
                'service_name' => $this->service->name,
                'appointment_datetime' => Carbon::parse('2026-12-13 00:00:00', 'Asia/Qatar'),
                'booking_date' => '2026-12-13',
                'start_time' => null,
                'staff_id' => null,
                'branch' => 'old_airport',
                'booking_agent_id' => $this->zoya->id,
                'created_by' => $this->zoya->id,
                'status' => 'pending',
                'price' => 150,
            ]);
            $pendingTimeAppt->forceFill(['created_at' => Carbon::parse('2026-12-03 15:00:00', 'Asia/Qatar')])->saveQuietly();

            $cancelledAppt = Appointment::create([
                'customer_name' => 'Dec3 Cancelled Excluded',
                'phone' => '+97455429992',
                'service_name' => $this->service->name,
                'appointment_datetime' => Carbon::parse('2026-12-13 16:00:00', 'Asia/Qatar'),
                'booking_date' => '2026-12-13',
                'start_time' => '16:00:00',
                'staff_id' => $this->stylist->id,
                'branch' => 'old_airport',
                'booking_agent_id' => $this->zoya->id,
                'created_by' => $this->zoya->id,
                'status' => 'cancelled',
                'price' => 150,
            ]);
            $cancelledAppt->forceFill(['created_at' => Carbon::parse('2026-12-03 16:00:00', 'Asia/Qatar')])->saveQuietly();

            // Log shift ONLY on Dec 1 (leaving Dec 2–5 with ZERO shift logs)
            AgentShiftLog::create([
                'user_id' => $this->zoya->id,
                'date' => '2026-12-01',
                'shift' => 'morning',
                'check_in_time' => '09:00',
                'check_out_time' => '16:45',
                'created_by' => $this->admin->id,
            ]);

            // 1. Executive KPI Hub passes agent + from + to in Open Agent Scorecard link
            $hubHtml = $this->actingAs($this->admin)
                ->get(route('kpi.hub', ['month' => '2026-12']))
                ->assertOk()
                ->getContent();

            $expectedDeepLink = route('kpi.agents.index', [
                'month' => '2026-12',
                'agent' => $this->zoya->id,
                'from' => '2026-12-01',
                'to' => '2026-12-11',
            ]);
            $this->assertStringContainsString(e($expectedDeepLink), $hubHtml);

            // 2. Agent Scorecard filtered to Zoya Dec 1 – Dec 5 shows ALL 5 days (including days with 0 shift logs)
            $response = $this->actingAs($this->admin)
                ->get(route('kpi.agents.index', [
                    'agent' => $this->zoya->id,
                    'from' => '2026-12-01',
                    'to' => '2026-12-05',
                ]))
                ->assertOk();

            $rows = collect($response->viewData('dailyLedgerRows'));
            $summary = $response->viewData('ledgerSummary');

            $this->assertCount(5, $rows);
            $this->assertSame(['2026-12-05', '2026-12-04', '2026-12-03', '2026-12-02', '2026-12-01'], $rows->pluck('date')->all());

            $dec1Row = $rows->firstWhere('date', '2026-12-01');
            $dec2Row = $rows->firstWhere('date', '2026-12-02');
            $dec3Row = $rows->firstWhere('date', '2026-12-03');

            $this->assertSame(14, $dec1Row['bookings_count']);
            $this->assertSame('7h 45m', $dec1Row['worked_label']);
            $this->assertSame('full', $dec1Row['hours_status']);

            $this->assertSame(0, $dec2Row['bookings_count']);
            $this->assertNull($dec2Row['shift_log']);

            $this->assertSame(3, $dec3Row['bookings_count']);
            $this->assertSame(1, $dec3Row['pending_time_count']);
            $this->assertNull($dec3Row['shift_log']);

            $this->assertSame(17, $summary['total_bookings']);
            $this->assertSame(65, $summary['period_target']);
            $this->assertSame(1, $summary['days_hit_target']);
            $this->assertSame('7h 45m', $summary['total_worked_label']);

            $html = $response->getContent();
            $this->assertStringContainsString('14 / 13', $html);
            $this->assertStringContainsString('3 / 13', $html);
            $this->assertStringContainsString('incl. 1 pending time', $html);
            $this->assertStringContainsString('Dec3 Pending Time Client', $html);
            $this->assertStringNotContainsString('Dec3 Cancelled Excluded', $html);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_one_click_shift_check_in_check_out_and_role_permissions(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-11 09:05:00', 'Asia/Qatar'));

        try {
            // 1. Zoya 1-click checks in for Morning shift
            $checkInRes = $this->actingAs($this->zoya)
                ->postJson(route('kpi.agent-shift-logs.check-in'), [
                    'shift' => 'morning',
                ])
                ->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('log.shift', 'morning')
                ->assertJsonPath('log.check_in_time', '09:05');

            $zoyaLog = AgentShiftLog::findOrFail($checkInRes->json('log.id'));
            $this->assertSame($this->zoya->id, (int) $zoyaLog->user_id);
            $this->assertSame('2026-12-11', $zoyaLog->date->format('Y-m-d'));
            $this->assertNull($zoyaLog->check_out_time);

            // 2. Duplicate open check-in is blocked with 422
            $this->actingAs($this->zoya)
                ->postJson(route('kpi.agent-shift-logs.check-in'), [
                    'shift' => 'evening',
                ])
                ->assertStatus(422)
                ->assertJsonPath('success', false);

            // 3. Zoya gets 403 attempting to check in for Areeba or edit/delete logs
            $this->actingAs($this->zoya)
                ->postJson(route('kpi.agent-shift-logs.check-in'), [
                    'user_id' => $this->areeba->id,
                    'shift' => 'morning',
                ])
                ->assertForbidden();

            $this->actingAs($this->zoya)
                ->put(route('kpi.agent-shift-logs.update', $zoyaLog), [
                    'date' => '2026-12-11',
                    'user_id' => $this->zoya->id,
                    'shift' => 'morning',
                    'check_in_time' => '08:00',
                ])
                ->assertForbidden();

            $this->actingAs($this->zoya)
                ->delete(route('kpi.agent-shift-logs.destroy', $zoyaLog))
                ->assertForbidden();

            // Areeba gets 403 attempting to check out Zoya's open shift
            $this->actingAs($this->areeba)
                ->postJson(route('kpi.agent-shift-logs.check-out', $zoyaLog))
                ->assertForbidden();

            // 4. Advance time to 16:45 (7h 40m worked -> full shift) and Zoya 1-click checks out
            Carbon::setTestNow(Carbon::parse('2026-12-11 16:45:00', 'Asia/Qatar'));

            $this->actingAs($this->zoya)
                ->postJson(route('kpi.agent-shift-logs.check-out', $zoyaLog))
                ->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('log.check_out_time', '16:45')
                ->assertJsonPath('log.worked_minutes', 460)
                ->assertJsonPath('log.worked_label', '7h 40m')
                ->assertJsonPath('log.hours_status', 'full');

            $zoyaLog->refresh();
            $this->assertSame('16:45', substr((string) $zoyaLog->check_out_time, 0, 5));

            // 5. Sales Coordinator (with default role preset) can backfill, edit, and delete shift logs
            $this->actingAs($this->salesCoordinator)
                ->post(route('kpi.agent-shift-logs.store'), [
                    'date' => '2026-12-09',
                    'user_id' => $this->areeba->id,
                    'shift' => 'evening',
                    'check_in_time' => '14:30',
                    'check_out_time' => '22:00',
                ])
                ->assertRedirect(route('kpi.agents.index'));

            $backfilled = AgentShiftLog::where('user_id', $this->areeba->id)->whereDate('date', '2026-12-09')->firstOrFail();

            $this->actingAs($this->salesCoordinator)
                ->put(route('kpi.agent-shift-logs.update', $backfilled), [
                    'date' => '2026-12-09',
                    'user_id' => $this->areeba->id,
                    'shift' => 'evening',
                    'check_in_time' => '14:30',
                    'check_out_time' => '22:15',
                ])
                ->assertRedirect(route('kpi.agents.index'));
            $this->assertSame('22:15', substr((string) $backfilled->fresh()->check_out_time, 0, 5));

            $coordHtml = $this->actingAs($this->salesCoordinator)
                ->get(route('kpi.agents.index'))
                ->assertOk()
                ->getContent();
            $this->assertStringContainsString('Manual Log', $coordHtml);
            $this->assertStringContainsString('shift-log-edit-btn', $coordHtml);

            $this->actingAs($this->salesCoordinator)
                ->delete(route('kpi.agent-shift-logs.destroy', $backfilled))
                ->assertRedirect(route('kpi.agents.index'));
            $this->assertDatabaseMissing('agent_shift_logs', ['id' => $backfilled->id]);
        } finally {
            Carbon::setTestNow();
        }
    }
}
