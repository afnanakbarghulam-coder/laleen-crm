<?php

namespace App\Console\Commands;

use App\Models\Service;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncServiceSteps extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'services:sync-steps
        {--apply : Write steps to the database (dry-run by default)}
        {--overwrite : Overwrite services that already have non-empty steps}
        {--only= : Comma-separated service IDs to limit sync}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Bulk sync standard operating procedure (SOP) treatment steps onto services.steps cleanly and idempotently.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $overwrite = (bool) $this->option('overwrite');
        $onlyRaw = $this->option('only');

        $catalogPath = database_path('data/service_steps.php');
        if (!is_file($catalogPath)) {
            $this->error("Master SOP catalog not found at {$catalogPath}.");
            return self::FAILURE;
        }

        $catalog = require $catalogPath;
        if (!is_array($catalog) || !isset($catalog['templates'], $catalog['services']) || !is_array($catalog['templates']) || !is_array($catalog['services'])) {
            $this->error('Invalid service_steps.php structure: expected "templates" and "services" arrays.');
            return self::FAILURE;
        }

        $templates = $catalog['templates'];
        $allServiceMap = $catalog['services'];

        // Validate every template and every service_id -> template_key mapping upfront
        $normalizedTemplates = [];
        foreach ($templates as $key => $rawSteps) {
            $clean = Service::normalizeSteps($rawSteps);
            if (empty($clean)) {
                $this->error("Template [{$key}] is empty or invalid.");
                return self::FAILURE;
            }
            if (count($clean) > 50) {
                $this->error("Template [{$key}] exceeds the 50-step limit (" . count($clean) . ' steps).');
                return self::FAILURE;
            }
            foreach ($clean as $idx => $stepText) {
                if (mb_strlen($stepText) > 255) {
                    $this->error("Template [{$key}] step #" . ($idx + 1) . ' exceeds 255 characters.');
                    return self::FAILURE;
                }
            }
            $normalizedTemplates[(string) $key] = $clean;
        }

        $invalidMappings = [];
        foreach ($allServiceMap as $serviceId => $templateKey) {
            if (!is_int($serviceId) && !ctype_digit((string) $serviceId)) {
                $invalidMappings[] = (string) $serviceId;
                continue;
            }
            if (!array_key_exists((string) $templateKey, $normalizedTemplates)) {
                $invalidMappings[] = "{$serviceId} => {$templateKey}";
            }
        }

        if (!empty($invalidMappings)) {
            $this->error('Invalid template mapping(s) in database/data/service_steps.php: ' . implode(', ', $invalidMappings));
            return self::FAILURE;
        }

        // Parse optional --only=6,7 filter
        $onlyIds = null;
        if ($onlyRaw !== null && trim((string) $onlyRaw) !== '') {
            $parts = array_filter(array_map('trim', explode(',', (string) $onlyRaw)), fn ($v) => $v !== '');
            $parsed = [];
            foreach ($parts as $part) {
                if (!ctype_digit($part) || (int) $part <= 0) {
                    $this->error("Invalid --only service ID: [{$part}]. Provide positive comma-separated integers.");
                    return self::FAILURE;
                }
                $parsed[] = (int) $part;
            }
            $onlyIds = array_values(array_unique($parsed));
        }

        $targetMap = [];
        $unmappedRequestedOnly = [];
        if ($onlyIds !== null) {
            foreach ($onlyIds as $id) {
                if (array_key_exists($id, $allServiceMap)) {
                    $targetMap[$id] = (string) $allServiceMap[$id];
                } else {
                    $unmappedRequestedOnly[] = $id;
                }
            }
        } else {
            foreach ($allServiceMap as $id => $templateKey) {
                $targetMap[(int) $id] = (string) $templateKey;
            }
        }

        $allMappedIds = array_map('intval', array_keys($allServiceMap));
        $targetIds = array_keys($targetMap);

        $existingServices = empty($targetIds)
            ? collect()
            : Service::query()->whereIn('id', $targetIds)->get()->keyBy('id');

        $unmappedDbServices = Service::query()
            ->when(!empty($allMappedIds), fn ($q) => $q->whereNotIn('id', $allMappedIds))
            ->orderBy('id')
            ->get(['id', 'name']);

        $pendingUpdates = [];
        $skippedExistingCount = 0;
        $alreadyIdenticalCount = 0;
        $missingIds = [];

        foreach ($targetMap as $serviceId => $templateKey) {
            /** @var Service|null $service */
            $service = $existingServices->get($serviceId);
            if (!$service) {
                $missingIds[] = $serviceId;
                continue;
            }

            $desiredSteps = $normalizedTemplates[$templateKey];
            $currentSteps = $service->normalizedSteps();

            if (!empty($currentSteps)) {
                if (!$overwrite) {
                    $skippedExistingCount++;
                    continue;
                }

                if ($currentSteps === $desiredSteps) {
                    $alreadyIdenticalCount++;
                    continue;
                }
            }

            $pendingUpdates[] = [
                'service' => $service,
                'template' => $templateKey,
                'steps' => $desiredSteps,
            ];
        }

        $updatedCount = 0;
        if ($apply && !empty($pendingUpdates)) {
            DB::transaction(function () use ($pendingUpdates, &$updatedCount): void {
                foreach ($pendingUpdates as $item) {
                    /** @var Service $service */
                    $service = $item['service'];
                    $service->steps = $item['steps'];
                    $service->save();
                    $updatedCount++;
                }
            });
        }

        // ---- Summary Output ----
        $modeLabel = $apply ? 'APPLY' : 'DRY-RUN';
        $this->info("=== Service SOP Steps Sync ({$modeLabel}" . ($overwrite ? ' · OVERWRITE' : '') . ') ===');
        $this->line('Total mapped in catalog: ' . count($allServiceMap));
        if ($onlyIds !== null) {
            $this->line('Filtered by --only: ' . count($targetMap) . ' mapped ID(s)');
            if (!empty($unmappedRequestedOnly)) {
                $this->warn('Requested --only ID(s) not in catalog: ' . implode(', ', $unmappedRequestedOnly));
            }
        }

        if ($apply) {
            $this->line("Updated: {$updatedCount}");
        } else {
            $this->line('Would update: ' . count($pendingUpdates));
        }

        $this->line("Skipped (already has steps): {$skippedExistingCount}");
        if ($overwrite && $alreadyIdenticalCount > 0) {
            $this->line("Unchanged (already identical): {$alreadyIdenticalCount}");
        }

        $this->line('Missing IDs (not found in DB): ' . count($missingIds));
        if (!empty($missingIds)) {
            $preview = count($missingIds) > 25
                ? implode(', ', array_slice($missingIds, 0, 25)) . ' ... (+' . (count($missingIds) - 25) . ' more)'
                : implode(', ', $missingIds);
            $this->line("  Missing IDs: {$preview}");
        }

        $this->line('Unmapped DB services: ' . $unmappedDbServices->count());
        if ($unmappedDbServices->isNotEmpty()) {
            $unmappedList = $unmappedDbServices
                ->take(20)
                ->map(fn (Service $s) => "#{$s->id} {$s->name}")
                ->implode(', ');
            if ($unmappedDbServices->count() > 20) {
                $unmappedList .= ' ... (+' . ($unmappedDbServices->count() - 20) . ' more)';
            }
            $this->line("  Unmapped DB: {$unmappedList}");
        }

        if (!$apply) {
            $this->comment('Dry-run complete. No database changes were written. Re-run with --apply to save.');
        }

        return self::SUCCESS;
    }
}
