<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('social_media_influencer_collabs')) {
            return;
        }

        Schema::table('social_media_influencer_collabs', function (Blueprint $table) {
            // Header Meta & Approval Workflow
            if (!Schema::hasColumn('social_media_influencer_collabs', 'coordinator_name')) {
                $table->string('coordinator_name', 120)->nullable()->after('specialist_id');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'request_date')) {
                $table->date('request_date')->nullable()->after('coordinator_name');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'approval_status')) {
                $table->string('approval_status', 32)->default('pending_approval')->index()->after('request_date');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'approval_notes')) {
                $table->text('approval_notes')->nullable()->after('approval_status');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'approved_at')) {
                $table->timestamp('approved_at')->nullable()->after('approved_by');
            }

            // 1. Influencer Profile
            if (!Schema::hasColumn('social_media_influencer_collabs', 'follower_engagement')) {
                $table->string('follower_engagement', 120)->nullable()->after('platform');
            }

            // 2. Scheduling & Location
            if (!Schema::hasColumn('social_media_influencer_collabs', 'arrival_time')) {
                $table->string('arrival_time', 32)->nullable()->after('visit_date');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'estimated_duration')) {
                $table->string('estimated_duration', 80)->nullable()->after('arrival_time');
            }

            // 3. The Exchange (Collaboration Terms)
            if (!Schema::hasColumn('social_media_influencer_collabs', 'service_1')) {
                $table->string('service_1', 150)->nullable()->after('estimated_duration');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'service_2')) {
                $table->string('service_2', 150)->nullable()->after('service_1');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'service_3')) {
                $table->string('service_3', 150)->nullable()->after('service_2');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'estimated_services_value_qar')) {
                $table->decimal('estimated_services_value_qar', 10, 2)->nullable()->after('service_3');
            }

            // 4. Content Strategy & Deliverables
            if (!Schema::hasColumn('social_media_influencer_collabs', 'primary_focus')) {
                $table->string('primary_focus', 180)->nullable()->after('estimated_services_value_qar');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'video_type')) {
                $table->string('video_type', 120)->nullable()->after('primary_focus');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'video_type_detail')) {
                $table->string('video_type_detail', 180)->nullable()->after('video_type');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'reels_tiktoks_qty')) {
                $table->string('reels_tiktoks_qty', 60)->nullable()->after('video_type_detail');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'stories_qty')) {
                $table->string('stories_qty', 60)->nullable()->after('reels_tiktoks_qty');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'static_posts_qty')) {
                $table->string('static_posts_qty', 60)->nullable()->after('stories_qty');
            }

            // 5. Production & Quality Details
            if (!Schema::hasColumn('social_media_influencer_collabs', 'filming_by')) {
                $table->string('filming_by', 120)->nullable()->after('static_posts_qty');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'equipment_expectations')) {
                $table->string('equipment_expectations', 150)->nullable()->after('filming_by');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'lighting_needs')) {
                $table->string('lighting_needs', 255)->nullable()->after('equipment_expectations');
            }

            // 6. Expected Results, Timeline & Proof
            if (!Schema::hasColumn('social_media_influencer_collabs', 'expected_live_date')) {
                $table->date('expected_live_date')->nullable()->after('lighting_needs');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'required_tags_mentions')) {
                $table->string('required_tags_mentions', 180)->nullable()->after('expected_live_date');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'expected_results_kpi')) {
                $table->string('expected_results_kpi', 150)->nullable()->after('required_tags_mentions');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'receive_raw_footage')) {
                $table->string('receive_raw_footage', 32)->nullable()->after('expected_results_kpi');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'live_post_url')) {
                $table->string('live_post_url', 500)->nullable()->after('receive_raw_footage');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'drive_folder_url')) {
                $table->string('drive_folder_url', 500)->nullable()->after('live_post_url');
            }
        });

        // Backfill pre-existing approved records cleanly
        DB::table('social_media_influencer_collabs')
            ->where('audience_approved_by_management', true)
            ->where('approval_status', 'pending_approval')
            ->update(['approval_status' => 'approved']);
    }

    public function down(): void
    {
        if (!Schema::hasTable('social_media_influencer_collabs')) {
            return;
        }

        $columns = [
            'coordinator_name',
            'request_date',
            'approval_status',
            'approval_notes',
            'approved_at',
            'follower_engagement',
            'arrival_time',
            'estimated_duration',
            'service_1',
            'service_2',
            'service_3',
            'estimated_services_value_qar',
            'primary_focus',
            'video_type',
            'video_type_detail',
            'reels_tiktoks_qty',
            'stories_qty',
            'static_posts_qty',
            'filming_by',
            'equipment_expectations',
            'lighting_needs',
            'expected_live_date',
            'required_tags_mentions',
            'expected_results_kpi',
            'receive_raw_footage',
            'live_post_url',
            'drive_folder_url',
        ];

        Schema::table('social_media_influencer_collabs', function (Blueprint $table) use ($columns) {
            $existing = array_values(array_filter($columns, fn (string $c) => Schema::hasColumn('social_media_influencer_collabs', $c)));
            if ($existing !== []) {
                $table->dropColumn($existing);
            }
        });
    }
};
