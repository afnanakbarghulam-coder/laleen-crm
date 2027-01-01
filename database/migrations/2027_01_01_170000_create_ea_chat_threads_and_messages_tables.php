<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ea_chat_threads')) {
            Schema::create('ea_chat_threads', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('title', 160)->default('New Chat');
                $table->text('summary')->nullable();
                $table->unsignedInteger('summarized_messages_count')->default(0);
                $table->timestamp('last_message_at')->nullable();
                $table->timestamp('archived_at')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'archived_at', 'last_message_at'], 'ea_chat_threads_user_active_last_idx');
            });
        }

        if (! Schema::hasTable('ea_chat_messages')) {
            Schema::create('ea_chat_messages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('thread_id')->constrained('ea_chat_threads')->cascadeOnDelete();
                $table->string('role', 20);
                $table->longText('content');
                $table->string('mode', 20)->default('fast');
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->index(['thread_id', 'id'], 'ea_chat_messages_thread_id_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ea_chat_messages');
        Schema::dropIfExists('ea_chat_threads');
    }
};
