<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('social_media_influencer_collabs')) {
            return;
        }

        Schema::table('social_media_influencer_collabs', function (Blueprint $table) {
            if (!Schema::hasColumn('social_media_influencer_collabs', 'service_1_id')) {
                $table->foreignId('service_1_id')
                    ->nullable()
                    ->after('estimated_duration')
                    ->constrained('services')
                    ->nullOnDelete();
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'service_2_id')) {
                $table->foreignId('service_2_id')
                    ->nullable()
                    ->after('service_1')
                    ->constrained('services')
                    ->nullOnDelete();
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'service_3_id')) {
                $table->foreignId('service_3_id')
                    ->nullable()
                    ->after('service_2')
                    ->constrained('services')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('social_media_influencer_collabs')) {
            return;
        }

        Schema::table('social_media_influencer_collabs', function (Blueprint $table) {
            foreach (['service_1_id', 'service_2_id', 'service_3_id'] as $col) {
                if (Schema::hasColumn('social_media_influencer_collabs', $col)) {
                    $table->dropConstrainedForeignId($col);
                }
            }
        });
    }
};
