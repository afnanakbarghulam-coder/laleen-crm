<?php

namespace Tests\Feature;

use App\Models\AdLeadEntry;
use App\Models\Appointment;
use App\Models\Combo;
use App\Models\KpiAgentTargetReport;
use App\Models\Service;
use App\Models\ShiftBlock;
use App\Models\ShiftPattern;
use App\Models\Staff;
use App\Models\User;
use App\Support\DashboardScorecardBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CsrfRecoveryAndChatAgentParityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $salonManager;
    private User $zoya;
    private User $areeba;
    private Staff $stylistA;
    private Staff $stylistB;
    private Service $haircut;
    private Service $manicure;
    private Combo $decideCombo;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-05 12:00:00', 'Asia/Qatar'));

        $this->admin = User::factory()->create([
            'name' => 'Afnan Admin',
            'email' => 'admin.csrfparity@laleen.qa',
            'role' => 'admin',
            'is_active' => true,
            'permissions' => User::defaultPermissionsForRole('admin'),
        ]);

        $this->salonManager = User::factory()->create([
            'name' => 'Ahana Salon Manager',
            'email' => 'ahana.csrfparity@laleen.qa',
            'role' => 'salon_manager',
            'is_active' => true,
            'permissions' => User::defaultPermissionsForRole('salon_manager'),
        ]);

        $this->zoya = User::factory()->create([
            'name' => 'Zoya Ali',
            'email' => 'zoya.csrfparity@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
            'permissions' => User::defaultPermissionsForRole('agent'),
        ]);

        $this->areeba = User::factory()->create([
            'name' => 'Areeba Khan',
            'email' => 'areeba.csrfparity@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
            'permissions' => User::defaultPermissionsForRole('agent'),
        ]);

        $this->haircut = Service::create(['name' => 'Haircut', 'price' => 120, 'duration' => 45]);
        $this->manicure = Service::create(['name' => 'Manicure', 'price' => 90, 'duration' => 45]);

        $this->decideCombo = Combo::create([
            'name' => 'Glow Duo Combo',
            'price' => 250,
            'quantity_included' => 2,
            'validity_days' => 30,
            'is_active' => true,
        ]);
        $this->decideCombo->services()->sync([$this->haircut->id, $this->manicure->id]);

        $this->stylistA = Staff::create([
            'name' => 'Sara Stylist A',
            'branch' => 'old_airport',
            'availability_status' => 'present',
            'bookable' => true,
        ]);
        $this->stylistB = Staff::create([
            'name' => 'Lina Stylist B',
            'branch' => 'old_airport',
            'availability_status' => 'present',
            'bookable' => true,
        ]);

        foreach ([$this->stylistA, $this->stylistB] as $st) {
            $st->services()->sync([$this->haircut->id, $this->manicure->id]);
            $pattern = ShiftPattern::create([
                'staff_id' => $st->id,
                'repeat_frequency' => 'weekly',
                'start_date' => '2026-12-01',
                'end_date' => null,
            ]);
            for ($dow = 0; $dow <= 6; $dow++) {
                ShiftBlock::create([
                    'shift_pattern_id' => $pattern->id,
                    'day_of_week' => $dow,
                    'start_time' => '09:00:00',
                    'end_time' => '22:00:00',
                ]);
            }
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_csrf_token_endpoint_session_lifetime_and_layout_guard(): void
    {
        // 1. Shift-safe session configuration defaults
        $sessionConfig = require base_path('config/session.php');
        $this->assertSame(720, (int) ($sessionConfig['lifetime'] ?? 0));
        $this->assertFalse((bool) ($sessionConfig['expire_on_close'] ?? true));
        $this->assertSame('lax', $sessionConfig['same_site'] ?? null);

        // 2. Unauthenticated requests are rejected cleanly
        $this->getJson(route('csrf.token'))->assertStatus(401);
        $this->get(route('csrf.token'))->assertRedirect(route('login'));

        // 3. Inactive user is rejected
        $inactiveAgent = User::factory()->create([
            'name' => 'Inactive Agent',
            'role' => 'agent',
            'is_active' => false,
        ]);
        $this->actingAs($inactiveAgent)
            ->getJson(route('csrf.token'))
            ->assertStatus(401);

        // 4. Authenticated Chat Agent receives a fresh JSON token with no-store Cache-Control
        $agentResp = $this->actingAs($this->zoya)
            ->getJson(route('csrf.token'))
            ->assertOk()
            ->assertJsonStructure(['token']);
        $this->assertNotEmpty($agentResp->json('token'));
        $this->assertStringContainsString('no-store', strtolower((string) $agentResp->headers->get('Cache-Control')));

        // 5. Portal-isolated Salon Staff can also refresh CSRF token without 403
        $salonStaffUser = User::factory()->create([
            'name' => 'Portal Beautician',
            'role' => 'salon_staff',
            'is_active' => true,
            'permissions' => User::defaultPermissionsForRole('salon_staff'),
        ]);
        $this->actingAs($salonStaffUser)
            ->getJson(route('csrf.token'))
            ->assertOk()
            ->assertJsonStructure(['token']);

        // 6. Both main CRM layout (Enhanced Calendar) and Staff Portal render meta csrf-token & LaleenCsrf guard
        $this->actingAs($this->zoya)
            ->get(route('appointments.calendar'))
            ->assertOk()
            ->assertSee('<meta name="csrf-token"', false)
            ->assertSee('window.LaleenCsrf', false)
            ->assertSee("Your session expired — please sign in again in a new tab, then click Save so you don't lose this booking.", false);

        $this->actingAs($salonStaffUser)
            ->get(route('portal.profile'))
            ->assertOk()
            ->assertSee('<meta name="csrf-token"', false)
            ->assertSee('window.LaleenCsrf', false);
    }

    public function test_zoya_and_areeba_scorecard_parity_across_scheduled_unscheduled_decide_combos_same_phone_distinct_and_salon_edits(): void
    {
        // Both Zoya and Areeba each create the exact same 6 distinct bookings today (Dec 5, 2026 Qatar time):
        //  1) Scheduled booking with assigned stylist
        //  2) Unscheduled queue / Pending Time booking (start_time = null, staff_id = null)
        //  3) Scheduled Decide in Salon booking (unassigned stylist)
        //  4) Decide in Salon Combo package booking (unassigned stylist, 0 immediate services -> choose in salon)
        //  5) Same-phone distinct booking #1 at 16:00 (Stylist A, Haircut)
        //  6) Same-phone distinct booking #2 at 16:00 ONLY 20 SECONDS LATER (Stylist B, Manicure — family/sister booking!)
        // PLUS 1 accidental identical double-submit within 15s (MUST deduplicate -> 0 extra)
        $agents = [
            ['user' => $this->zoya, 'key' => 'zoya', 'phonePrefix' => '+9745511'],
            ['user' => $this->areeba, 'key' => 'areeba', 'phonePrefix' => '+9745522'],
        ];

        $createdForEditCheck = [];

        foreach ($agents as $idx => $entry) {
            /** @var User $agent */
            $agent = $entry['user'];
            $p = $entry['phonePrefix'];
            $hourOffset = $idx * 2; // prevent stylist slot collision between Zoya and Areeba

            Carbon::setTestNow(Carbon::parse('2026-12-05 11:00:00', 'Asia/Qatar'));

            // 1. Scheduled booking with stylist (omitting booking_agent_id -> self-defaults to logged-in Chat Agent)
            $r1 = $this->actingAs($agent)->postJson(route('appointments.store'), [
                'customer_name' => "{$agent->name} Scheduled Client",
                'phone' => "{$p}0001",
                'branch' => 'old_airport',
                'booking_date' => '2026-12-07',
                'appointment_datetime' => sprintf('2026-12-07 %02d:00:00', 10 + $hourOffset),
                'service_name' => ['Haircut'],
                'staff_id' => $this->stylistA->id,
                'service_staff' => [$this->stylistA->id],
            ])->assertCreated();
            $createdForEditCheck[$entry['key']]['put_update'] = Appointment::findOrFail($r1->json('appointment.id'));

            // 2. Unscheduled queue / Pending Time booking (start_time = null, staff_id = null)
            $this->actingAs($agent)->postJson(route('appointments.store'), [
                'customer_name' => "{$agent->name} Unscheduled Client",
                'phone' => "{$p}0002",
                'branch' => 'old_airport',
                'booking_date' => '2026-12-08',
                'unscheduled' => 1,
                'service_name' => ['Manicure'],
                'booking_agent_id' => (string) $agent->id,
            ])->assertCreated();

            // 3. Scheduled Decide in Salon booking with unassigned stylist
            $r3 = $this->actingAs($agent)->postJson(route('appointments.store'), [
                'customer_name' => "{$agent->name} Decide Client",
                'phone' => "{$p}0003",
                'branch' => 'old_airport',
                'booking_date' => '2026-12-08',
                'appointment_datetime' => sprintf('2026-12-08 %02d:00:00', 11 + $hourOffset),
                'decide_in_salon' => 1,
                'staff_id' => null,
                'booking_agent_id' => (string) $agent->id,
            ])->assertCreated();
            $createdForEditCheck[$entry['key']]['full_update'] = Appointment::findOrFail($r3->json('appointment.id'));

            // 4. Decide in Salon Combo package booking (unassigned stylist)
            $this->actingAs($agent)->postJson(route('appointments.store'), [
                'customer_name' => "{$agent->name} Combo Decide Client",
                'phone' => "{$p}0004",
                'branch' => 'old_airport',
                'booking_date' => '2026-12-09',
                'appointment_datetime' => sprintf('2026-12-09 %02d:00:00', 12 + $hourOffset),
                'staff_id' => null,
                'booking_agent_id' => (string) $agent->id,
                'packages' => [[
                    'combo_id' => $this->decideCombo->id,
                    'immediate_service_ids' => [],
                ]],
            ])->assertCreated();

            // 5. Same-phone booking #1 at 16:00 (Stylist A, Haircut)
            $r5 = $this->actingAs($agent)->postJson(route('appointments.store'), [
                'customer_name' => "{$agent->name} Family Primary",
                'phone' => "{$p}0005",
                'branch' => 'old_airport',
                'booking_date' => '2026-12-10',
                'appointment_datetime' => sprintf('2026-12-10 %02d:00:00', 16 + $hourOffset),
                'service_name' => ['Haircut'],
                'staff_id' => $this->stylistA->id,
                'service_staff' => [$this->stylistA->id],
                'booking_agent_id' => (string) $agent->id,
            ])->assertCreated();
            $appt5 = Appointment::findOrFail($r5->json('appointment.id'));

            // 6. Same-phone DISTINCT booking #2 ONLY 20 SECONDS LATER (same date & time, Stylist B + Manicure -> MUST COUNT!)
            Carbon::setTestNow(Carbon::parse('2026-12-05 11:00:20', 'Asia/Qatar'));
            $this->actingAs($agent)->postJson(route('appointments.store'), [
                'customer_name' => "{$agent->name} Family Sister",
                'phone' => "{$p}0005",
                'branch' => 'old_airport',
                'booking_date' => '2026-12-10',
                'appointment_datetime' => sprintf('2026-12-10 %02d:00:00', 16 + $hourOffset),
                'service_name' => ['Manicure'],
                'staff_id' => $this->stylistB->id,
                'service_staff' => [$this->stylistB->id],
                'booking_agent_id' => (string) $agent->id,
            ])->assertCreated();

            // 7. True accidental identical double-submit 15s after booking #5 -> MUST deduplicate (0 extra)
            $dup = Appointment::create([
                'customer_name' => $appt5->customer_name,
                'phone' => $appt5->phone,
                'customer_id' => $appt5->customer_id,
                'branch' => 'old_airport',
                'booking_date' => '2026-12-10',
                'start_time' => sprintf('%02d:00:00', 16 + $hourOffset),
                'appointment_datetime' => Carbon::parse(sprintf('2026-12-10 %02d:00:00', 16 + $hourOffset), 'Asia/Qatar'),
                'service_name' => 'Haircut',
                'staff_id' => $this->stylistA->id,
                'booking_agent_id' => $agent->id,
                'booking_agent_type' => Appointment::BOOKING_AGENT_TYPE_AGENT,
                'created_by' => $agent->id,
                'status' => 'confirmed',
                'price' => 120,
            ]);
            $dup->forceFill(['created_at' => Carbon::parse('2026-12-05 11:00:15', 'Asia/Qatar')])->saveQuietly();
        }

        // Now Salon Manager edits BOTH Zoya's and Areeba's bookings via BOTH PUT /appointments/{id} AND /full-edit,
        // attempting to overwrite booking_agent_id to 'salon_staff' or empty -> original Chat Agent MUST stay locked!
        Carbon::setTestNow(Carbon::parse('2026-12-05 13:00:00', 'Asia/Qatar'));

        foreach (['zoya' => $this->zoya, 'areeba' => $this->areeba] as $key => $agent) {
            /** @var Appointment $putTarget */
            $putTarget = $createdForEditCheck[$key]['put_update'];
            $this->actingAs($this->salonManager)
                ->putJson(route('appointments.update', $putTarget), [
                    'customer_name' => $putTarget->customer_name,
                    'phone' => $putTarget->phone,
                    'appointment_datetime' => $putTarget->appointment_datetime->format('Y-m-d H:i:s'),
                    'service_name' => ['Haircut'],
                    'branch' => 'old_airport',
                    'staff_id' => $this->stylistA->id,
                    'booking_agent_id' => '', // non-admin omitting/clearing must NOT 422 or wipe attribution
                ])
                ->assertOk();
            $this->assertSame($agent->id, (int) $putTarget->fresh()->booking_agent_id);
            $this->assertSame(Appointment::BOOKING_AGENT_TYPE_AGENT, $putTarget->fresh()->booking_agent_type);

            /** @var Appointment $fullTarget */
            $fullTarget = $createdForEditCheck[$key]['full_update'];
            $this->actingAs($this->salonManager)
                ->putJson(route('appointments.fullUpdate', $fullTarget), [
                    'customer_name' => $fullTarget->customer_name,
                    'phone' => $fullTarget->phone,
                    'branch' => 'old_airport',
                    'booking_date' => $fullTarget->booking_date,
                    'appointment_datetime' => $fullTarget->appointment_datetime->format('Y-m-d H:i:s'),
                    'decide_in_salon' => 1,
                    'booking_agent_id' => 'salon_staff',
                    'notes' => 'Salon manager updated note',
                ])
                ->assertOk();
            $this->assertSame($agent->id, (int) $fullTarget->fresh()->booking_agent_id);
            $this->assertSame(Appointment::BOOKING_AGENT_TYPE_AGENT, $fullTarget->fresh()->booking_agent_type);
        }

        // Verify EXACT 1-to-1 parity (6 Today / 6 MTD, incl. 1 pending time) across ALL 4 surfaces for BOTH Zoya & Areeba:
        // 1. KPI Hub (/kpis)
        $hubSc = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => '2026-12']))
            ->assertOk()
            ->viewData('scorecard');

        foreach (['zoya', 'areeba'] as $key) {
            $this->assertSame(6, $hubSc[$key]['today_bookings'], "KPI Hub Today's Quota mismatch for {$key}");
            $this->assertSame(6, $hubSc[$key]['mtd_bookings'], "KPI Hub Bookings MTD mismatch for {$key}");
            $this->assertSame(1, $hubSc[$key]['today_pending_time_count'], "KPI Hub pending time mismatch for {$key}");
        }
        $this->assertSame(12, $hubSc['laden']['today_bookings_count']);

        // 2. Home Dashboard (/dashboard via DashboardScorecardBuilder)
        $dashCards = collect((new DashboardScorecardBuilder(
            Carbon::parse('2026-12-01', 'Asia/Qatar'),
            Carbon::parse('2026-12-05', 'Asia/Qatar'),
            $this->admin
        ))->build())->keyBy('key');

        foreach (['zoya', 'areeba'] as $key) {
            $this->assertSame('6 / 65', $dashCards[$key]['kpis'][0]['value_label'], "Dashboard MTD mismatch for {$key}");
            $this->assertSame('6 / 13', $dashCards[$key]['kpis'][1]['value_label'], "Dashboard Today's Quota mismatch for {$key}");
        }

        // 3. Live Agent Target Scorecards (/kpis/agents)
        $liveAgents = collect(KpiAgentTargetReport::liveAgentScorecards('2026-12'))->keyBy('id');
        foreach ([$this->zoya, $this->areeba] as $agent) {
            $this->assertSame(6, $liveAgents[$agent->id]['today_bookings']);
            $this->assertSame(6, $liveAgents[$agent->id]['mtd_bookings']);
            $this->assertSame(1, $liveAgents[$agent->id]['today_pending_time_count']);
        }

        // 4. Staff Portal (/my-profile?tab=performance) — INCLUDING name-mismatch resilience (rename Zoya's display name to 'Z. Ali' while email stays zoya...)
        $this->zoya->update(['name' => 'Z. Ali']);
        $zoyaPortal = $this->actingAs($this->zoya->fresh())
            ->get('/my-profile?tab=performance')
            ->assertOk()
            ->viewData('performanceScorecard');
        $this->assertSame(6, $zoyaPortal['raw']['today_bookings']);
        $this->assertSame(6, $zoyaPortal['raw']['mtd_bookings']);

        $areebaPortal = $this->actingAs($this->areeba)
            ->get('/my-profile?tab=performance')
            ->assertOk()
            ->viewData('performanceScorecard');
        $this->assertSame(6, $areebaPortal['raw']['today_bookings']);
        $this->assertSame(6, $areebaPortal['raw']['mtd_bookings']);
    }

    public function test_backfill_command_fixes_zoya_areeba_and_all_chat_agents_idempotently_without_touching_paid_ads_attribution(): void
    {
        $thirdAgent = User::factory()->create([
            'name' => 'Hina Remote Agent',
            'email' => 'hina.agent@laleen.qa',
            'role' => 'agent',
            'is_active' => true,
        ]);

        // Seed a Paid Ads 14-day AdLeadEntry linked to a client booked by Zoya
        $adEntry = AdLeadEntry::create([
            'date' => '2026-12-01',
            'customer_name' => 'Paid Ads Zoya Client',
            'phone' => '+97455990101',
            'category' => 'Haircut',
            'branch' => 'old_airport',
            'ticket_amount' => 320,
            'old_airport_amount' => 320,
        ]);

        $makeAppt = function (array $attrs): Appointment {
            return Appointment::create(array_merge([
                'customer_name' => 'Backfill Target',
                'phone' => '+97455990100',
                'service_name' => 'Haircut',
                'appointment_datetime' => Carbon::parse('2026-12-06 12:00:00', 'Asia/Qatar'),
                'booking_date' => '2026-12-06',
                'start_time' => '12:00:00',
                'staff_id' => $this->stylistA->id,
                'branch' => 'old_airport',
                'status' => 'confirmed',
                'price' => 120,
            ], $attrs));
        };

        // 1. Zoya created row with NULL booking_agent_id + salon_staff type (and matches Paid Ads lead phone)
        $zoyaNull = $makeAppt([
            'customer_name' => 'Paid Ads Zoya Client',
            'phone' => '+97455990101',
            'created_by' => $this->zoya->id,
            'booking_agent_id' => null,
            'booking_agent_type' => Appointment::BOOKING_AGENT_SALON_STAFF,
        ]);

        // 2. Zoya created row with CORRUPTED self ID + salon_staff type (previously invisible to scopeScheduledForAgentQuota!)
        $zoyaCorruptType = $makeAppt([
            'customer_name' => 'Zoya Corrupted Type Client',
            'phone' => '+97455990102',
            'created_by' => $this->zoya->id,
            'booking_agent_id' => $this->zoya->id,
            'booking_agent_type' => Appointment::BOOKING_AGENT_SALON_STAFF,
        ]);

        // 3. Areeba created row with NULL booking_agent_id
        $areebaNull = $makeAppt([
            'customer_name' => 'Areeba Missing Agent Client',
            'phone' => '+97455990103',
            'created_by' => $this->areeba->id,
            'booking_agent_id' => null,
            'booking_agent_type' => null,
        ]);

        // 4. 3rd dynamic Chat Agent created row with NULL booking_agent_id
        $hinaNull = $makeAppt([
            'customer_name' => 'Hina Missing Agent Client',
            'phone' => '+97455990104',
            'created_by' => $thirdAgent->id,
            'booking_agent_id' => null,
            'booking_agent_type' => null,
        ]);

        // 5. Salon Manager walk-in (NOT a Chat Agent -> MUST NEVER be touched)
        $salonWalkIn = $makeAppt([
            'customer_name' => 'Salon Walk-in Client',
            'phone' => '+97455990105',
            'created_by' => $this->salonManager->id,
            'booking_agent_id' => null,
            'booking_agent_type' => Appointment::BOOKING_AGENT_SALON_STAFF,
        ]);

        // Dry-run previews all 4 across Zoya, Areeba & Hina without mutating
        $this->artisan('appointments:backfill-agent-attribution', ['--dry-run' => true])
            ->expectsOutputToContain('Mode: DRY-RUN')
            ->expectsOutputToContain('4 candidate appointment(s) would be updated')
            ->assertExitCode(0);

        $this->assertNull($zoyaNull->fresh()->booking_agent_id);
        $this->assertSame(Appointment::BOOKING_AGENT_SALON_STAFF, $zoyaCorruptType->fresh()->booking_agent_type);

        // Apply fixes all 4 cleanly
        $this->artisan('appointments:backfill-agent-attribution', ['--apply' => true])
            ->expectsOutputToContain('Mode: APPLY')
            ->expectsOutputToContain('4 appointment(s) updated')
            ->assertExitCode(0);

        $this->assertSame($this->zoya->id, (int) $zoyaNull->fresh()->booking_agent_id);
        $this->assertSame(Appointment::BOOKING_AGENT_TYPE_AGENT, $zoyaNull->fresh()->booking_agent_type);

        $this->assertSame($this->zoya->id, (int) $zoyaCorruptType->fresh()->booking_agent_id);
        $this->assertSame(Appointment::BOOKING_AGENT_TYPE_AGENT, $zoyaCorruptType->fresh()->booking_agent_type);

        $this->assertSame($this->areeba->id, (int) $areebaNull->fresh()->booking_agent_id);
        $this->assertSame(Appointment::BOOKING_AGENT_TYPE_AGENT, $areebaNull->fresh()->booking_agent_type);

        $this->assertSame($thirdAgent->id, (int) $hinaNull->fresh()->booking_agent_id);
        $this->assertSame(Appointment::BOOKING_AGENT_TYPE_AGENT, $hinaNull->fresh()->booking_agent_type);

        // Salon walk-in & Paid Ads 14-day attribution are completely untouched
        $this->assertNull($salonWalkIn->fresh()->booking_agent_id);
        $this->assertSame(Appointment::BOOKING_AGENT_SALON_STAFF, $salonWalkIn->fresh()->booking_agent_type);
        $this->assertSame(320.0, (float) $adEntry->fresh()->ticket_amount);
        $this->assertSame(320.0, (float) $adEntry->fresh()->old_airport_amount);

        // Second --apply run is 100% idempotent (0 candidates)
        $this->artisan('appointments:backfill-agent-attribution', ['--apply' => true])
            ->expectsOutputToContain('0 candidate appointments found')
            ->assertExitCode(0);

        // And Zoya's scorecard now immediately reflects both repaired bookings (+2)!
        $sc = $this->actingAs($this->admin)
            ->get(route('kpi.hub', ['month' => '2026-12']))
            ->viewData('scorecard');
        $this->assertSame(2, $sc['zoya']['today_bookings']);
        $this->assertSame(1, $sc['areeba']['today_bookings']);
    }
}
