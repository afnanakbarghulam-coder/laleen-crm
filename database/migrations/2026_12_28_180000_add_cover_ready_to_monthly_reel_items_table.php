<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('monthly_reel_items') && ! Schema::hasColumn('monthly_reel_items', 'cover_ready')) {
            Schema::table('monthly_reel_items', function (Blueprint $table) {
                $table->boolean('cover_ready')->default(false)->after('cover_lockup_title');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('monthly_reel_items') && Schema::hasColumn('monthly_reel_items', 'cover_ready')) {
            Schema::table('monthly_reel_items', function (Blueprint $table) {
                $table->dropColumn('cover_ready');
            });
        }
    }
};
