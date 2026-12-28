<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_ea_meetings')) {
            return;
        }

        Schema::table('ai_ea_meetings', function (Blueprint $table) {
            if (! Schema::hasColumn('ai_ea_meetings', 'provider')) {
                $table->string('provider', 40)->default('meetstream')->after('status');
            }
            if (! Schema::hasColumn('ai_ea_meetings', 'transcript_id')) {
                $table->string('transcript_id', 160)->nullable()->index()->after('recall_bot_id');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('ai_ea_meetings')) {
            return;
        }

        Schema::table('ai_ea_meetings', function (Blueprint $table) {
            if (Schema::hasColumn('ai_ea_meetings', 'transcript_id')) {
                $table->dropColumn('transcript_id');
            }
            if (Schema::hasColumn('ai_ea_meetings', 'provider')) {
                $table->dropColumn('provider');
            }
        });
    }
};
