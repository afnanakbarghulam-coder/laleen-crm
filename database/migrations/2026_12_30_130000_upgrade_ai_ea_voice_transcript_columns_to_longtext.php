<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            // SQLite TEXT/JSON columns already support full multi-megabyte UTF-8 transcripts.
            return;
        }

        if (Schema::hasTable('ai_ea_voice_sessions')) {
            DB::statement('ALTER TABLE `ai_ea_voice_sessions` MODIFY `transcript_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL, MODIFY `summary` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL');
        }

        if (Schema::hasTable('ai_ea_meetings')) {
            DB::statement('ALTER TABLE `ai_ea_meetings` MODIFY `transcript_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL, MODIFY `summary` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL');
        }
    }

    public function down(): void
    {
        // Non-destructive: keep LONGTEXT capacity intact so existing long bilingual transcripts are never truncated.
    }
};
