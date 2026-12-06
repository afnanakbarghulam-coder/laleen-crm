<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('services')) {
            return;
        }

        if (!Schema::hasColumn('services', 'exclude_from_beauty_planner')) {
            Schema::table('services', function (Blueprint $table) {
                $col = $table->boolean('exclude_from_beauty_planner')->default(false)->index();
                if (Schema::hasColumn('services', 'rebooking_interval_days')) {
                    $col->after('rebooking_interval_days');
                }
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('services') || !Schema::hasColumn('services', 'exclude_from_beauty_planner')) {
            return;
        }

        Schema::table('services', function (Blueprint $table) {
            if (Schema::hasIndex('services', 'services_exclude_from_beauty_planner_index')) {
                $table->dropIndex('services_exclude_from_beauty_planner_index');
            }
            $table->dropColumn('exclude_from_beauty_planner');
        });
    }
};
