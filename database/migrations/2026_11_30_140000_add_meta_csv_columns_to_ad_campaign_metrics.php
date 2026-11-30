<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ad_metric_import_logs')) {
            Schema::table('ad_metric_import_logs', function (Blueprint $table) {
                if (!Schema::hasColumn('ad_metric_import_logs', 'source')) {
                    $table->string('source', 30)->default('screenshot')->index()->after('workspace');
                }
                if (!Schema::hasColumn('ad_metric_import_logs', 'snapshot_key')) {
                    $table->string('snapshot_key', 80)->nullable()->index()->after('branch');
                }
                if (!Schema::hasColumn('ad_metric_import_logs', 'original_filename')) {
                    $table->string('original_filename', 255)->nullable()->after('snapshot_key');
                }
            });
        }

        if (!Schema::hasTable('ad_campaign_metrics')) {
            return;
        }

        Schema::table('ad_campaign_metrics', function (Blueprint $table) {
            if (!Schema::hasColumn('ad_campaign_metrics', 'snapshot_key')) {
                $table->string('snapshot_key', 80)->default('rolling')->index()->after('region');
            }
            if (!Schema::hasColumn('ad_campaign_metrics', 'delivery_status')) {
                $table->string('delivery_status', 40)->nullable()->index()->after('campaign_name');
            }
            if (!Schema::hasColumn('ad_campaign_metrics', 'attribution_setting')) {
                $table->string('attribution_setting', 120)->nullable()->after('delivery_status');
            }
            if (!Schema::hasColumn('ad_campaign_metrics', 'result_indicator')) {
                $table->string('result_indicator', 180)->nullable()->after('results_count');
            }
            if (!Schema::hasColumn('ad_campaign_metrics', 'ad_set_budget')) {
                $table->string('ad_set_budget', 80)->nullable()->after('cost_per_result');
            }
            if (!Schema::hasColumn('ad_campaign_metrics', 'ad_set_budget_type')) {
                $table->string('ad_set_budget_type', 40)->nullable()->after('ad_set_budget');
            }
            if (!Schema::hasColumn('ad_campaign_metrics', 'ends_at_label')) {
                $table->string('ends_at_label', 60)->nullable()->after('ad_set_budget_type');
            }
            if (!Schema::hasColumn('ad_campaign_metrics', 'results_initial')) {
                $table->unsignedBigInteger('results_initial')->nullable()->after('cost_per_lpv');
            }
            if (!Schema::hasColumn('ad_campaign_metrics', 'results_initial_indicator')) {
                $table->string('results_initial_indicator', 180)->nullable()->after('results_initial');
            }
        });

        $existingIndexes = collect(Schema::getIndexes('ad_campaign_metrics'))->pluck('name')->all();

        Schema::table('ad_campaign_metrics', function (Blueprint $table) use ($existingIndexes) {
            if (in_array('ad_campaign_metrics_workspace_campaign_unique', $existingIndexes, true)) {
                $table->dropUnique('ad_campaign_metrics_workspace_campaign_unique');
            }

            if (!in_array('ad_campaign_metrics_snapshot_campaign_unique', $existingIndexes, true)) {
                $table->unique(
                    ['workspace', 'snapshot_key', 'normalized_campaign_key'],
                    'ad_campaign_metrics_snapshot_campaign_unique'
                );
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('ad_campaign_metrics')) {
            $existingIndexes = collect(Schema::getIndexes('ad_campaign_metrics'))->pluck('name')->all();

            Schema::table('ad_campaign_metrics', function (Blueprint $table) use ($existingIndexes) {
                if (in_array('ad_campaign_metrics_snapshot_campaign_unique', $existingIndexes, true)) {
                    $table->dropUnique('ad_campaign_metrics_snapshot_campaign_unique');
                }
                if (!in_array('ad_campaign_metrics_workspace_campaign_unique', $existingIndexes, true)) {
                    $table->unique(
                        ['workspace', 'normalized_campaign_key'],
                        'ad_campaign_metrics_workspace_campaign_unique'
                    );
                }

                $dropCols = array_values(array_filter([
                    'snapshot_key',
                    'delivery_status',
                    'attribution_setting',
                    'result_indicator',
                    'ad_set_budget',
                    'ad_set_budget_type',
                    'ends_at_label',
                    'results_initial',
                    'results_initial_indicator',
                ], fn (string $col) => Schema::hasColumn('ad_campaign_metrics', $col)));

                if ($dropCols !== []) {
                    $table->dropColumn($dropCols);
                }
            });
        }

        if (Schema::hasTable('ad_metric_import_logs')) {
            Schema::table('ad_metric_import_logs', function (Blueprint $table) {
                $dropLogCols = array_values(array_filter([
                    'source',
                    'snapshot_key',
                    'original_filename',
                ], fn (string $col) => Schema::hasColumn('ad_metric_import_logs', $col)));

                if ($dropLogCols !== []) {
                    $table->dropColumn($dropLogCols);
                }
            });
        }
    }
};
