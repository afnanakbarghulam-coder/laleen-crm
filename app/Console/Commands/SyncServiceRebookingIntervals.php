<?php

namespace App\Console\Commands;

use App\Models\Service;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncServiceRebookingIntervals extends Command
{
    protected $signature = 'services:sync-intervals
        {--apply : Write intervals/exclusions to DB (dry-run by default)}
        {--overwrite : Overwrite services that already have a non-null interval or exclusion set}
        {--only= : Comma-separated service IDs to limit sync}';

    protected $description = 'Bulk sync Beauty Planner rebooking intervals and non-recurring exclusions onto services cleanly and idempotently.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $overwrite = (bool) $this->option('overwrite');
        $onlyRaw = $this->option('only');

        $catalogPath = database_path('data/service_rebooking_intervals.php');
        if (!is_file($catalogPath)) {
            $this->error("Master interval catalog not found at {$catalogPath}.");
            return self::FAILURE;
        }

        $catalog = require $catalogPath;
        if (!is_array($catalog) || empty($catalog)) {
            $this->error('Invalid service_rebooking_intervals.php structure: expected non-empty service ID map.');
            return self::FAILURE;
        }

        // Validate all mapped entries upfront before touching the database
        $validatedMap = [];
        foreach ($catalog as $rawId => $entry) {
            if ((!is_int($rawId) && !ctype_digit((string) $rawId)) || (int) $rawId <= 0) {
                $this->error("Invalid service ID key [{$rawId}] in service_rebooking_intervals.php.");
                return self::FAILURE;
            }
            if (!is_array($entry) || !array_key_exists('rebooking_interval_days', $entry) || !array_key_exists('exclude_from_beauty_planner', $entry)) {
                $this->error("Invalid config entry for service #{$rawId}: expected rebooking_interval_days and exclude_from_beauty_planner.");
                return self::FAILURE;
            }
            if (!is_bool($entry['exclude_from_beauty_planner'])) {
                $this->error("Invalid exclude_from_beauty_planner value for service #{$rawId}: expected boolean.");
                return self::FAILURE;
            }

            $exclude = $entry['exclude_from_beauty_planner'];
            $days = $entry['rebooking_interval_days'];

            if ($exclude) {
                if ($days !== null) {
                    $this->error("Excluded service #{$rawId} must have rebooking_interval_days = null.");
                    return self::FAILURE;
                }
            } else {
                if (!is_int($days) || $days < 1 || $days > 730) {
                    $this->error("Recurring service #{$rawId} must have integer rebooking_interval_days between 1 and 730.");
                    return self::FAILURE;
                }
            }

            $validatedMap[(int) $rawId] = [
                'rebooking_interval_days' => $days,
                'exclude_from_beauty_planner' => $exclude,
            ];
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
                if (array_key_exists($id, $validatedMap)) {
                    $targetMap[$id] = $validatedMap[$id];
                } else {
                    $unmappedRequestedOnly[] = $id;
                }
            }
        } else {
            $targetMap = $validatedMap;
        }

        $allMappedIds = array_keys($validatedMap);
        $targetIds = array_keys($targetMap);

        $existingServices = empty($targetIds)
            ? collect()
            : Service::query()->whereIn('id', $targetIds)->get()->keyBy('id');

        $unmappedDbServices = Service::query()
            ->when(!empty($allMappedIds), fn ($q) => $q->whereNotIn('id', $allMappedIds))
            ->orderBy('id')
            ->get(['id', 'name']);

        $pendingUpdates = [];
        $skippedConfiguredCount = 0;
        $alreadyIdenticalCount = 0;
        $missingIds = [];

        foreach ($targetMap as $serviceId => $desired) {
            /** @var Service|null $service */
            $service = $existingServices->get($serviceId);
            if (!$service) {
                $missingIds[] = $serviceId;
                continue;
            }

            $currentDays = $service->rebooking_interval_days !== null ? (int) $service->rebooking_interval_days : null;
            $currentExclude = (bool) $service->exclude_from_beauty_planner;
            $alreadyConfigured = ($currentDays !== null) || $currentExclude;

            if ($alreadyConfigured) {
                if (!$overwrite) {
                    $skippedConfiguredCount++;
                    continue;
                }

                if ($currentDays === $desired['rebooking_interval_days'] && $currentExclude === $desired['exclude_from_beauty_planner']) {
                    $alreadyIdenticalCount++;
                    continue;
                }
            }

            $pendingUpdates[] = [
                'service' => $service,
                'rebooking_interval_days' => $desired['rebooking_interval_days'],
                'exclude_from_beauty_planner' => $desired['exclude_from_beauty_planner'],
            ];
        }

        $updatedCount = 0;
        if ($apply && !empty($pendingUpdates)) {
            DB::transaction(function () use ($pendingUpdates, &$updatedCount): void {
                foreach ($pendingUpdates as $item) {
                    /** @var Service $service */
                    $service = $item['service'];
                    $service->rebooking_interval_days = $item['rebooking_interval_days'];
                    $service->exclude_from_beauty_planner = $item['exclude_from_beauty_planner'];
                    $service->save();
                    $updatedCount++;
                }
            });
        }

        // ---- Summary Output ----
        $modeLabel = $apply ? 'APPLY' : 'DRY-RUN';
        $this->info("=== Service Rebooking Intervals Sync ({$modeLabel}" . ($overwrite ? ' · OVERWRITE' : '') . ') ===');
        $this->line('Total mapped: ' . count($validatedMap));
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

        $this->line("Skipped: {$skippedConfiguredCount}");
        if ($overwrite && $alreadyIdenticalCount > 0) {
            $this->line("Unchanged (already identical): {$alreadyIdenticalCount}");
        }

        $this->line('Missing IDs: ' . count($missingIds));
        if (!empty($missingIds)) {
            $preview = count($missingIds) > 25
                ? implode(', ', array_slice($missingIds, 0, 25)) . ' ... (+' . (count($missingIds) - 25) . ' more)'
                : implode(', ', $missingIds);
            $this->line("  Missing IDs list: {$preview}");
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
