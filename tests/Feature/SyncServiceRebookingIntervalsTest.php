<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\AppointmentService;
use App\Models\Customer;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\User;
use App\Support\ClientMaintenancePlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SyncServiceRebookingIntervalsTest extends TestCase
{
    use RefreshDatabase;

    private function createServiceWithId(int $id, array $overrides = []): Service
    {
        $now = now();
        $payload = array_merge([
            'id' => $id,
            'name' => 'Service #' . $id,
            'price' => 150,
            'duration' => 45,
            'description' => 'Original description',
            'steps' => json_encode(['Step 1', 'Step 2']),
            'rebooking_interval_days' => null,
            'exclude_from_beauty_planner' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides);

        DB::table('services')->insert($payload);

        return Service::findOrFail($id);
    }

    public function test_master_catalog_covers_all_154_service_ids_with_valid_intervals_and_exclusions(): void
    {
        $catalog = require database_path('data/service_rebooking_intervals.php');

        $expectedIds = array_merge(range(6, 123), range(125, 160));
        $this->assertCount(154, $expectedIds);
        $this->assertCount(154, $catalog);
        $this->assertSame($expectedIds, array_keys($catalog));

        $counts = ['excluded' => 0, 14 => 0, 21 => 0, 30 => 0, 45 => 0, 60 => 0, 90 => 0];
        foreach ($catalog as $id => $entry) {
            $this->assertIsArray($entry, "Entry #{$id} must be an array");
            $this->assertArrayHasKey('rebooking_interval_days', $entry);
            $this->assertArrayHasKey('exclude_from_beauty_planner', $entry);
            $this->assertIsBool($entry['exclude_from_beauty_planner']);

            if ($entry['exclude_from_beauty_planner']) {
                $this->assertNull($entry['rebooking_interval_days'], "Excluded service #{$id} must have null interval");
                $counts['excluded']++;
            } else {
                $days = $entry['rebooking_interval_days'];
                $this->assertIsInt($days, "Recurring service #{$id} must have int interval");
                $this->assertGreaterThanOrEqual(1, $days);
                $this->assertLessThanOrEqual(730, $days);
                $this->assertArrayHasKey($days, $counts);
                $counts[$days]++;
            }
        }

        $this->assertSame([
            'excluded' => 23,
            14 => 15,
            21 => 26,
            30 => 46,
            45 => 14,
            60 => 14,
            90 => 16,
        ], $counts);
    }

    public function test_dry_run_makes_zero_writes_and_apply_syncs_only_interval_and_exclusion_columns(): void
    {
        // ID 21 -> 14d recurring, ID 50 -> excluded (one-off), ID 64 -> 90d recurring, ID 999 -> unmapped
        $svc21 = $this->createServiceWithId(21, [
            'name' => 'Eyebrow Threading',
            'price' => 45,
            'duration' => 15,
            'steps' => json_encode(['Sanitize', 'Thread', 'Soothe']),
        ]);
        $svc50 = $this->createServiceWithId(50, [
            'name' => 'Gel Polish Removal',
            'price' => 50,
            'duration' => 20,
            'steps' => json_encode(['Buff', 'Soak', 'Remove']),
        ]);
        $svc64 = $this->createServiceWithId(64, [
            'name' => 'Keratin Smoothing',
            'price' => 650,
            'duration' => 150,
            'rebooking_interval_days' => 75, // already configured -> must be skipped unless --overwrite
        ]);
        $svcUnmapped = $this->createServiceWithId(999, [
            'name' => 'Custom Unmapped Service',
            'price' => 300,
        ]);

        // Dry run: 0 writes
        $this->artisan('services:sync-intervals')
            ->expectsOutputToContain('Total mapped: 154')
            ->expectsOutputToContain('Would update: 2')
            ->expectsOutputToContain('Skipped: 1')
            ->expectsOutputToContain('Unmapped DB services: 1')
            ->assertExitCode(0);

        $this->assertNull($svc21->fresh()->rebooking_interval_days);
        $this->assertFalse((bool) $svc50->fresh()->exclude_from_beauty_planner);
        $this->assertSame(75, $svc64->fresh()->rebooking_interval_days);

        // Apply without overwrite: updates 21 and 50, skips 64, leaves steps/price/duration untouched
        $this->artisan('services:sync-intervals', ['--apply' => true])
            ->expectsOutputToContain('Updated: 2')
            ->expectsOutputToContain('Skipped: 1')
            ->assertExitCode(0);

        $svc21->refresh();
        $svc50->refresh();
        $svc64->refresh();
        $svcUnmapped->refresh();

        $this->assertSame(14, $svc21->rebooking_interval_days);
        $this->assertFalse($svc21->exclude_from_beauty_planner);
        $this->assertSame(['Sanitize', 'Thread', 'Soothe'], $svc21->steps);
        $this->assertEquals(45.0, (float) $svc21->price);
        $this->assertSame(15, $svc21->duration);

        $this->assertNull($svc50->rebooking_interval_days);
        $this->assertTrue($svc50->exclude_from_beauty_planner);
        $this->assertSame(['Buff', 'Soak', 'Remove'], $svc50->steps);
        $this->assertEquals(50.0, (float) $svc50->price);

        $this->assertSame(75, $svc64->rebooking_interval_days);
        $this->assertNull($svcUnmapped->rebooking_interval_days);
        $this->assertFalse($svcUnmapped->exclude_from_beauty_planner);

        // Apply with --overwrite and --only=64 updates only ID 64 to 90d
        $this->artisan('services:sync-intervals', [
            '--apply' => true,
            '--overwrite' => true,
            '--only' => '64',
        ])
            ->expectsOutputToContain('Updated: 1')
            ->assertExitCode(0);

        $this->assertSame(90, $svc64->fresh()->rebooking_interval_days);
        $this->assertFalse($svc64->fresh()->exclude_from_beauty_planner);
    }

    public function test_client_maintenance_planner_excludes_flagged_one_off_services_and_honors_custom_intervals(): void
    {
        $bridalExcluded = Service::create([
            'name' => 'Bridal Makeup',
            'price' => 1500,
            'duration' => 120,
            'rebooking_interval_days' => null,
            'exclude_from_beauty_planner' => true,
        ]);
        $keratin90 = Service::create([
            'name' => 'Keratin Treatment',
            'price' => 700,
            'duration' => 150,
            'rebooking_interval_days' => 90,
            'exclude_from_beauty_planner' => false,
        ]);
        $threading14 = Service::create([
            'name' => 'Eyebrow Threading',
            'price' => 45,
            'duration' => 15,
            'rebooking_interval_days' => 14,
            'exclude_from_beauty_planner' => false,
        ]);
        $fallbackRecurring = Service::create([
            'name' => 'Classic Facial',
            'price' => 250,
            'duration' => 60,
            'rebooking_interval_days' => null,
            'exclude_from_beauty_planner' => false,
        ]);

        $customer = Customer::create([
            'name' => 'Nadia PlannerTest',
            'phone' => '+97455110022',
        ]);

        // Visit 40 days ago with Bridal (excluded), Keratin (90d -> NOT due yet), Threading (14d -> overdue), Classic Facial (null fallback 28d -> overdue)
        $visitAt = now()->subDays(40)->setTime(14, 0);
        $appt = Appointment::create([
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'phone' => $customer->phone,
            'service_name' => 'Bridal Makeup, Keratin Treatment, Eyebrow Threading, Classic Facial',
            'appointment_datetime' => $visitAt,
            'booking_date' => $visitAt->toDateString(),
            'start_time' => '14:00:00',
            'status' => 'completed',
            'branch' => 'old_airport',
            'price' => 2495,
        ]);

        foreach ([$bridalExcluded, $keratin90, $threading14, $fallbackRecurring] as $svc) {
            AppointmentService::create([
                'appointment_id' => $appt->id,
                'service_id' => $svc->id,
                'name' => $svc->name,
                'price' => $svc->price,
                'original_price' => $svc->price,
                'duration' => $svc->duration,
                'start_time' => $visitAt,
            ]);
        }

        $planner = new ClientMaintenancePlanner();
        $schedule = $planner->scheduleForCustomer($customer);
        $namesInSchedule = $schedule->pluck('service_name')->all();

        // Excluded Bridal Makeup must NEVER appear (no 28d fallback!)
        $this->assertNotContains('Bridal Makeup', $namesInSchedule);
        $this->assertContains('Keratin Treatment', $namesInSchedule);
        $this->assertContains('Eyebrow Threading', $namesInSchedule);
        $this->assertContains('Classic Facial', $namesInSchedule);

        $keratinRow = $schedule->firstWhere('service_name', 'Keratin Treatment');
        $threadingRow = $schedule->firstWhere('service_name', 'Eyebrow Threading');
        $facialRow = $schedule->firstWhere('service_name', 'Classic Facial');

        $this->assertSame(90, $keratinRow->interval_days);
        $this->assertSame('upcoming', $keratinRow->urgency);

        $this->assertSame(14, $threadingRow->interval_days);
        $this->assertSame('overdue', $threadingRow->urgency);

        $this->assertSame(ClientMaintenancePlanner::DEFAULT_INTERVAL_DAYS, $facialRow->interval_days);
        $this->assertSame('overdue', $facialRow->urgency);

        // dueQueue() should only return Threading and Classic Facial, never Bridal or not-yet-due Keratin
        $dueNames = $planner->dueQueue()->where('customer_id', $customer->id)->pluck('service_name')->all();
        $this->assertNotContains('Bridal Makeup', $dueNames);
        $this->assertNotContains('Keratin Treatment', $dueNames);
        $this->assertContains('Eyebrow Threading', $dueNames);
        $this->assertContains('Classic Facial', $dueNames);
    }

    public function test_service_controller_persists_exclude_from_beauty_planner_and_clears_interval(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $category = ServiceCategory::create(['name' => 'Bridal', 'sort_order' => 1]);

        $this->actingAs($admin)
            ->post(route('services.store'), [
                'name' => 'Event Hair Styling',
                'category_id' => $category->id,
                'price' => 350,
                'duration' => 60,
                'rebooking_interval_days' => 30,
                'exclude_from_beauty_planner' => '1',
            ])
            ->assertRedirect();

        $svc = Service::where('name', 'Event Hair Styling')->firstOrFail();
        $this->assertTrue($svc->exclude_from_beauty_planner);
        $this->assertNull($svc->rebooking_interval_days);

        // Unchecking exclusion and setting interval 21d saves cleanly
        $this->actingAs($admin)
            ->put(route('services.update', $svc), [
                'name' => 'Event Hair Styling',
                'category_id' => $category->id,
                'price' => 350,
                'duration' => 60,
                'rebooking_interval_days' => 21,
                'exclude_from_beauty_planner' => '0',
            ])
            ->assertRedirect();

        $svc->refresh();
        $this->assertFalse($svc->exclude_from_beauty_planner);
        $this->assertSame(21, $svc->rebooking_interval_days);
    }
}
