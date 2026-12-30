<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('telegram_config') && ! Schema::hasColumn('telegram_config', 'autonomous_followup_enabled')) {
            Schema::table('telegram_config', function (Blueprint $table) {
                $table->boolean('autonomous_followup_enabled')->default(true)->after('bot_enabled');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('telegram_config') && Schema::hasColumn('telegram_config', 'autonomous_followup_enabled')) {
            Schema::table('telegram_config', function (Blueprint $table) {
                $table->dropColumn('autonomous_followup_enabled');
            });
        }
    }
};
