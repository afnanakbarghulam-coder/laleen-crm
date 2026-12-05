<?php

namespace Tests\Feature;

use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SyncServiceStepsCommandTest extends TestCase
{
    use RefreshDatabase;

    private function createServiceWithId(int $id, array $attributes = []): Service
    {
        $service = new Service();
        $service->id = $id;
        $service->name = $attributes['name'] ?? "Salon Service #{$id}";
        $service->category_id = $attributes['category_id'] ?? null;
        $service->description = $attributes['description'] ?? "Description for service #{$id}";
        $service->steps = $attributes['steps'] ?? null;
        $service->photo = $attributes['photo'] ?? null;
        $service->price = $attributes['price'] ?? 120;
        $service->duration = $attributes['duration'] ?? 45;
        $service->save();

        return $service->fresh();
    }

    public function test_master_sop_catalog_maps_all_154_service_ids_to_valid_non_empty_templates(): void
    {
        $catalogPath = database_path('data/service_steps.php');
        $this->assertFileExists($catalogPath);

        $catalog = require $catalogPath;
        $this->assertIsArray($catalog);
        $this->assertArrayHasKey('templates', $catalog);
        $this->assertArrayHasKey('services', $catalog);

        $templates = $catalog['templates'];
        $servicesMap = $catalog['services'];

        // Exact 154 mapped service IDs: 6..123 (118) + 125..160 (36) = 154
        $expectedIds = array_merge(range(6, 123), range(125, 160));
        $this->assertCount(154, $servicesMap);
        $this->assertSame($expectedIds, array_keys($servicesMap));

        // Every template is a valid non-empty list of strings matching ServiceController validation rules
        foreach ($templates as $key => $rawSteps) {
            $normalized = Service::normalizeSteps($rawSteps);
            $this->assertNotEmpty($normalized, "Template [{$key}] must contain at least one step.");
            $this->assertLessThanOrEqual(50, count($normalized), "Template [{$key}] must not exceed 50 steps.");
            foreach ($normalized as $step) {
                $this->assertIsString($step);
                $this->assertLessThanOrEqual(255, mb_strlen($step), "Template [{$key}] step exceeds 255 chars.");
            }
        }

        // Every mapped service ID points to an existing template
        foreach ($servicesMap as $serviceId => $templateKey) {
            $this->assertArrayHasKey(
                $templateKey,
                $templates,
                "Service ID {$serviceId} references unknown template [{$templateKey}]."
            );
        }

        // Spot-check key mappings across categories
        $this->assertSame('express_manicure', $servicesMap[6]);
        $this->assertSame('full_manicure', $servicesMap[7]);
        $this->assertSame('anti_dandruff_herbal', $servicesMap[79]);
        $this->assertSame('six_services_offer', $servicesMap[138]);
        $this->assertSame('hard_gel_removal', $servicesMap[159]);
        $this->assertSame('root_own_color', $servicesMap[160]);
    }

    public function test_dry_run_mode_prints_summary_and_makes_zero_database_writes(): void
    {
        $s6 = $this->createServiceWithId(6, ['name' => 'Express Manicure', 'steps' => null]);
        $s7 = $this->createServiceWithId(7, ['name' => 'Full Manicure', 'steps' => ['Custom existing step']]);
        $unmapped = $this->createServiceWithId(999, ['name' => 'Brand New Custom Service', 'steps' => null]);

        $this->artisan('services:sync-steps')
            ->assertExitCode(0)
            ->expectsOutputToContain('DRY-RUN')
            ->expectsOutputToContain('Total mapped in catalog: 154')
            ->expectsOutputToContain('Would update: 1')
            ->expectsOutputToContain('Skipped (already has steps): 1')
            ->expectsOutputToContain('Missing IDs (not found in DB): 152')
            ->expectsOutputToContain('Unmapped DB services: 1')
            ->expectsOutputToContain('#999 Brand New Custom Service')
            ->expectsOutputToContain('No database changes were written');

        $this->assertNull($s6->fresh()->steps);
        $this->assertSame(['Custom existing step'], $s7->fresh()->steps);
        $this->assertNull($unmapped->fresh()->steps);
    }

    public function test_apply_populates_empty_steps_preserves_other_columns_and_is_idempotent(): void
    {
        $category = ServiceCategory::create(['name' => 'Nails']);

        $s6 = $this->createServiceWithId(6, [
            'name' => 'Express Manicure',
            'category_id' => $category->id,
            'description' => 'Quick neat nail care',
            'photo' => 'services/manicure.jpg',
            'price' => 65,
            'duration' => 30,
            'steps' => null,
        ]);
        $s7 = $this->createServiceWithId(7, [
            'name' => 'Full Manicure',
            'category_id' => $category->id,
            'price' => 110,
            'duration' => 50,
            'steps' => [],
        ]);

        // First --apply writes both empty services
        $this->artisan('services:sync-steps', ['--apply' => true])
            ->assertExitCode(0)
            ->expectsOutputToContain('APPLY')
            ->expectsOutputToContain('Updated: 2')
            ->expectsOutputToContain('Skipped (already has steps): 0');

        $catalog = require database_path('data/service_steps.php');

        $s6->refresh();
        $s7->refresh();

        $this->assertSame($catalog['templates']['express_manicure'], $s6->steps);
        $this->assertSame($catalog['templates']['express_manicure'], $s6->normalizedSteps());
        $this->assertSame($catalog['templates']['full_manicure'], $s7->steps);

        // Verify non-step columns were NOT modified
        $this->assertSame('Express Manicure', $s6->name);
        $this->assertSame($category->id, $s6->category_id);
        $this->assertSame('Quick neat nail care', $s6->description);
        $this->assertSame('services/manicure.jpg', $s6->photo);
        $this->assertEquals(65, (float) $s6->price);
        $this->assertSame(30, (int) $s6->duration);

        // Re-running --apply is 100% idempotent (skips both already-populated services)
        $this->artisan('services:sync-steps', ['--apply' => true])
            ->assertExitCode(0)
            ->expectsOutputToContain('Updated: 0')
            ->expectsOutputToContain('Skipped (already has steps): 2');
    }

    public function test_existing_manual_steps_are_preserved_by_default_and_replaced_only_with_overwrite(): void
    {
        $manualSteps = ['Custom manager step 1', 'Custom manager step 2'];
        $s6 = $this->createServiceWithId(6, ['name' => 'Express Manicure', 'steps' => $manualSteps]);
        $s8 = $this->createServiceWithId(8, ['name' => 'Express Pedicure', 'steps' => null]);

        $catalog = require database_path('data/service_steps.php');

        // Default --apply preserves manual steps on #6 and populates empty #8
        $this->artisan('services:sync-steps', ['--apply' => true])
            ->assertExitCode(0)
            ->expectsOutputToContain('Updated: 1')
            ->expectsOutputToContain('Skipped (already has steps): 1');

        $this->assertSame($manualSteps, $s6->fresh()->steps);
        $this->assertSame($catalog['templates']['express_pedicure'], $s8->fresh()->steps);

        // --apply --overwrite replaces #6 with catalog SOP and leaves already-identical #8 unchanged
        $this->artisan('services:sync-steps', ['--apply' => true, '--overwrite' => true])
            ->assertExitCode(0)
            ->expectsOutputToContain('Updated: 1')
            ->expectsOutputToContain('Unchanged (already identical): 1');

        $this->assertSame($catalog['templates']['express_manicure'], $s6->fresh()->steps);
        $this->assertSame($catalog['templates']['express_pedicure'], $s8->fresh()->steps);

        // Re-running --apply --overwrite is idempotent (0 updates)
        $this->artisan('services:sync-steps', ['--apply' => true, '--overwrite' => true])
            ->assertExitCode(0)
            ->expectsOutputToContain('Updated: 0')
            ->expectsOutputToContain('Unchanged (already identical): 2');
    }

    public function test_only_option_limits_sync_strictly_to_specified_service_ids(): void
    {
        $s6 = $this->createServiceWithId(6, ['name' => 'Express Manicure', 'steps' => null]);
        $s7 = $this->createServiceWithId(7, ['name' => 'Full Manicure', 'steps' => null]);
        $s8 = $this->createServiceWithId(8, ['name' => 'Express Pedicure', 'steps' => null]);
        $s9 = $this->createServiceWithId(9, ['name' => 'Full Pedicure', 'steps' => null]);

        $catalog = require database_path('data/service_steps.php');

        $this->artisan('services:sync-steps', ['--apply' => true, '--only' => '6,7'])
            ->assertExitCode(0)
            ->expectsOutputToContain('Filtered by --only: 2 mapped ID(s)')
            ->expectsOutputToContain('Updated: 2');

        $this->assertSame($catalog['templates']['express_manicure'], $s6->fresh()->steps);
        $this->assertSame($catalog['templates']['full_manicure'], $s7->fresh()->steps);
        $this->assertNull($s8->fresh()->steps);
        $this->assertNull($s9->fresh()->steps);
    }

    public function test_services_page_renders_populated_step_counts_and_steps_with_zero_errors_after_apply(): void
    {
        $admin = User::factory()->create([
            'name' => 'Admin Boss',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->createServiceWithId(6, ['name' => 'Express Manicure', 'steps' => null]);
        $this->createServiceWithId(7, ['name' => 'Full Manicure', 'steps' => null]);
        $this->createServiceWithId(79, ['name' => 'Anti-Dandruff Herbal', 'steps' => null]);

        $this->artisan('services:sync-steps', ['--apply' => true])->assertExitCode(0);

        $response = $this->actingAs($admin)->get(route('services.index'));

        $response->assertOk()
            ->assertSee('Express Manicure')
            ->assertSee('5 steps')
            ->assertSee('Full Manicure')
            ->assertSee('7 steps')
            ->assertSee('Anti-Dandruff Herbal')
            ->assertSee('Sanitize hands')
            ->assertSee('Application of herbal oil');
    }
}
