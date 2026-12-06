<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('social_daily_story_logs') && !Schema::hasColumn('social_daily_story_logs', 'stories_plan')) {
            Schema::table('social_daily_story_logs', function (Blueprint $table) {
                $table->text('stories_plan')->nullable()->after('stories_count');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('social_daily_story_logs') && Schema::hasColumn('social_daily_story_logs', 'stories_plan')) {
            Schema::table('social_daily_story_logs', function (Blueprint $table) {
                $table->dropColumn('stories_plan');
            });
        }
    }
};
