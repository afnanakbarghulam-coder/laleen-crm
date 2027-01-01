<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ea_chat_messages') && ! Schema::hasColumn('ea_chat_messages', 'attachments')) {
            Schema::table('ea_chat_messages', function (Blueprint $table) {
                $table->json('attachments')->nullable()->after('mode');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ea_chat_messages') && Schema::hasColumn('ea_chat_messages', 'attachments')) {
            Schema::table('ea_chat_messages', function (Blueprint $table) {
                $table->dropColumn('attachments');
            });
        }
    }
};
