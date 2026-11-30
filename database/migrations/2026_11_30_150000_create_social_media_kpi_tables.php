<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('social_media_kpi_settings')) {
            Schema::create('social_media_kpi_settings', function (Blueprint $table) {
                $table->id();
                $table->string('month_key', 7)->index();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedSmallInteger('min_reels_per_week')->nullable();
                $table->unsignedSmallInteger('min_stories_per_day')->nullable();
                $table->unsignedSmallInteger('min_offer_stories_per_day')->default(2);
                $table->unsignedInteger('inbound_queries_target')->nullable();
                $table->boolean('is_baseline_month')->default(false);
                $table->string('employment_stage', 32)->default('trial_2_weeks');
                $table->string('working_hours', 120)->nullable();
                $table->string('weekly_off', 60)->nullable();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['month_key', 'user_id'], 'sm_kpi_settings_month_user_unique');
            });
        }

        if (!Schema::hasTable('social_media_drive_audits')) {
            Schema::create('social_media_drive_audits', function (Blueprint $table) {
                $table->id();
                $table->date('audit_date')->index();
                $table->string('month_key', 7)->index();
                $table->foreignId('specialist_id')->nullable()->constrained('users')->nullOnDelete();
                $table->boolean('passed')->default(true);
                $table->unsignedInteger('unfiled_clips_count')->default(0);
                $table->boolean('within_48h_sla')->default(true);
                $table->text('notes')->nullable();
                $table->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('social_media_dm_spot_checks')) {
            Schema::create('social_media_dm_spot_checks', function (Blueprint $table) {
                $table->id();
                $table->date('check_date')->index();
                $table->string('month_key', 7)->index();
                $table->foreignId('specialist_id')->nullable()->constrained('users')->nullOnDelete();
                $table->json('platforms_checked')->nullable();
                $table->boolean('replied_within_15_min')->default(true);
                $table->boolean('routed_to_whatsapp_100')->default(true);
                $table->boolean('passed')->default(true);
                $table->text('notes')->nullable();
                $table->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('social_media_influencer_collabs')) {
            Schema::create('social_media_influencer_collabs', function (Blueprint $table) {
                $table->id();
                $table->string('month_key', 7)->index();
                $table->foreignId('specialist_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('branch', 32)->index();
                $table->string('influencer_name', 150);
                $table->string('handle', 120)->nullable();
                $table->string('platform', 32)->default('instagram');
                $table->date('visit_date')->nullable();
                $table->string('tracked_link_or_code', 180)->nullable();
                $table->boolean('audience_approved_by_management')->default(false);
                $table->boolean('posted_within_72h_with_link')->default(false);
                $table->boolean('clean_video_saved_to_drive')->default(false);
                $table->text('notes')->nullable();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('social_media_inbound_queries')) {
            Schema::create('social_media_inbound_queries', function (Blueprint $table) {
                $table->id();
                $table->date('log_date')->index();
                $table->string('month_key', 7)->index();
                $table->foreignId('specialist_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('platform', 32)->index();
                $table->unsignedInteger('whatsapp_link_clicks')->default(0);
                $table->unsignedInteger('dm_handoffs')->default(0);
                $table->text('notes')->nullable();
                $table->foreignId('logged_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('social_media_content_logs')) {
            Schema::create('social_media_content_logs', function (Blueprint $table) {
                $table->id();
                $table->string('month_key', 7)->index();
                $table->date('week_start')->index();
                $table->foreignId('specialist_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('platform', 32)->default('instagram')->index();
                $table->string('content_type', 32)->default('reel');
                $table->unsignedInteger('planned_count')->default(0);
                $table->unsignedInteger('posted_on_time_count')->default(0);
                $table->unsignedSmallInteger('offer_stories_compliant_days')->default(0);
                $table->unsignedInteger('offer_graphics_requested')->default(0);
                $table->unsignedInteger('offer_graphics_on_time_error_free')->default(0);
                $table->text('notes')->nullable();
                $table->foreignId('logged_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('social_content_plans')) {
            Schema::table('social_content_plans', function (Blueprint $table) {
                if (!Schema::hasColumn('social_content_plans', 'platform')) {
                    $table->string('platform', 32)->default('instagram')->after('format');
                }
                if (!Schema::hasColumn('social_content_plans', 'content_type')) {
                    $table->string('content_type', 32)->nullable()->after('platform');
                }
                if (!Schema::hasColumn('social_content_plans', 'has_offer_link')) {
                    $table->boolean('has_offer_link')->default(false)->after('content_type');
                }
                if (!Schema::hasColumn('social_content_plans', 'on_time')) {
                    $table->boolean('on_time')->default(true)->after('has_offer_link');
                }
                if (!Schema::hasColumn('social_content_plans', 'error_free')) {
                    $table->boolean('error_free')->default(true)->after('on_time');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('social_content_plans')) {
            Schema::table('social_content_plans', function (Blueprint $table) {
                $cols = array_values(array_filter(
                    ['platform', 'content_type', 'has_offer_link', 'on_time', 'error_free'],
                    fn (string $c) => Schema::hasColumn('social_content_plans', $c)
                ));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        Schema::dropIfExists('social_media_content_logs');
        Schema::dropIfExists('social_media_inbound_queries');
        Schema::dropIfExists('social_media_influencer_collabs');
        Schema::dropIfExists('social_media_dm_spot_checks');
        Schema::dropIfExists('social_media_drive_audits');
        Schema::dropIfExists('social_media_kpi_settings');
    }
};
