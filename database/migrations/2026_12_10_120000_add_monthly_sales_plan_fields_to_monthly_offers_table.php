<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('monthly_offers')) {
            return;
        }

        Schema::table('monthly_offers', function (Blueprint $table) {
            if (! Schema::hasColumn('monthly_offers', 'price_label')) {
                $table->string('price_label', 80)->nullable()->after('promo_price_qar');
            }
            if (! Schema::hasColumn('monthly_offers', 'funnel_role')) {
                $table->string('funnel_role', 80)->nullable()->after('category');
            }
            if (! Schema::hasColumn('monthly_offers', 'channel_strategy')) {
                $table->string('channel_strategy', 40)->default('organic_upsell')->after('funnel_role')->index();
            }
            if (! Schema::hasColumn('monthly_offers', 'paid_ad_priority')) {
                $table->string('paid_ad_priority', 60)->nullable()->after('channel_strategy');
            }
            if (! Schema::hasColumn('monthly_offers', 'campaign_group')) {
                $table->string('campaign_group', 80)->nullable()->after('paid_ad_priority');
            }
            if (! Schema::hasColumn('monthly_offers', 'organic_status')) {
                $table->string('organic_status', 30)->default('needs_setup')->after('campaign_group');
            }
            if (! Schema::hasColumn('monthly_offers', 'workflow_status')) {
                $table->string('workflow_status', 30)->default('to_setup')->after('organic_status');
            }
            if (! Schema::hasColumn('monthly_offers', 'workflow_steps')) {
                $table->text('workflow_steps')->nullable()->after('workflow_status');
            }
            if (! Schema::hasColumn('monthly_offers', 'content_plan_notes')) {
                $table->text('content_plan_notes')->nullable()->after('workflow_steps');
            }
            if (! Schema::hasColumn('monthly_offers', 'stories_notes')) {
                $table->text('stories_notes')->nullable()->after('content_plan_notes');
            }
            if (! Schema::hasColumn('monthly_offers', 'wave_1_label')) {
                $table->string('wave_1_label', 60)->nullable()->after('stories_notes');
            }
            if (! Schema::hasColumn('monthly_offers', 'wave_1_hook')) {
                $table->string('wave_1_hook', 255)->nullable()->after('wave_1_label');
            }
            if (! Schema::hasColumn('monthly_offers', 'wave_2_label')) {
                $table->string('wave_2_label', 60)->nullable()->after('wave_1_hook');
            }
            if (! Schema::hasColumn('monthly_offers', 'wave_2_hook')) {
                $table->string('wave_2_hook', 255)->nullable()->after('wave_2_label');
            }
            if (! Schema::hasColumn('monthly_offers', 'flyer_status')) {
                $table->string('flyer_status', 30)->default('to_design')->after('graphic_post_path');
            }
            if (! Schema::hasColumn('monthly_offers', 'flyer_audit_note')) {
                $table->text('flyer_audit_note')->nullable()->after('flyer_status');
            }
            if (! Schema::hasColumn('monthly_offers', 'flyer_path')) {
                $table->string('flyer_path')->nullable()->after('flyer_audit_note');
            }
            if (! Schema::hasColumn('monthly_offers', 'flyer_name')) {
                $table->string('flyer_name', 255)->nullable()->after('flyer_path');
            }
            if (! Schema::hasColumn('monthly_offers', 'flyer_mime')) {
                $table->string('flyer_mime', 100)->nullable()->after('flyer_name');
            }
            if (! Schema::hasColumn('monthly_offers', 'flyer_uploaded_at')) {
                $table->timestamp('flyer_uploaded_at')->nullable()->after('flyer_mime');
            }
            if (! Schema::hasColumn('monthly_offers', 'videos_done')) {
                $table->unsignedSmallInteger('videos_done')->default(0)->after('flyer_uploaded_at');
            }
            if (! Schema::hasColumn('monthly_offers', 'videos_target')) {
                $table->unsignedSmallInteger('videos_target')->default(0)->after('videos_done');
            }
            if (! Schema::hasColumn('monthly_offers', 'ad_creatives_done')) {
                $table->unsignedSmallInteger('ad_creatives_done')->default(0)->after('videos_target');
            }
            if (! Schema::hasColumn('monthly_offers', 'ad_creatives_target')) {
                $table->unsignedSmallInteger('ad_creatives_target')->default(0)->after('ad_creatives_done');
            }
            if (! Schema::hasColumn('monthly_offers', 'quota_shared_with_offer_id')) {
                $table->foreignId('quota_shared_with_offer_id')
                    ->nullable()
                    ->after('ad_creatives_target')
                    ->constrained('monthly_offers')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('monthly_offers')) {
            return;
        }

        if (Schema::hasColumn('monthly_offers', 'quota_shared_with_offer_id')) {
            Schema::table('monthly_offers', function (Blueprint $table) {
                $table->dropConstrainedForeignId('quota_shared_with_offer_id');
            });
        }

        $cols = [
            'price_label',
            'funnel_role',
            'channel_strategy',
            'paid_ad_priority',
            'campaign_group',
            'organic_status',
            'workflow_status',
            'workflow_steps',
            'content_plan_notes',
            'stories_notes',
            'wave_1_label',
            'wave_1_hook',
            'wave_2_label',
            'wave_2_hook',
            'flyer_status',
            'flyer_audit_note',
            'flyer_path',
            'flyer_name',
            'flyer_mime',
            'flyer_uploaded_at',
            'videos_done',
            'videos_target',
            'ad_creatives_done',
            'ad_creatives_target',
        ];

        $existing = array_values(array_filter($cols, fn (string $c) => Schema::hasColumn('monthly_offers', $c)));
        if (! empty($existing)) {
            Schema::table('monthly_offers', function (Blueprint $table) use ($existing) {
                $table->dropColumn($existing);
            });
        }
    }
};
