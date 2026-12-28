<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_ea_voice_sessions')) {
            Schema::create('ai_ea_voice_sessions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('interaction_id', 180)->nullable()->index();
                $table->string('model', 80)->default('gemini-live-1');
                $table->string('voice_name', 64)->default('Nika');
                $table->string('status', 32)->default('active')->index();
                $table->json('transcript_json')->nullable();
                $table->json('tool_calls_json')->nullable();
                $table->text('summary')->nullable();
                $table->json('action_items_json')->nullable();
                $table->unsignedInteger('duration_seconds')->default(0);
                $table->timestamp('sent_to_owner_at')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('ended_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('ai_ea_meetings')) {
            Schema::create('ai_ea_meetings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('meet_url', 500);
                $table->string('title', 200);
                $table->string('status', 32)->default('scheduled')->index();
                $table->string('recall_bot_id', 160)->nullable()->index();
                $table->string('recall_region', 40)->nullable();
                $table->string('target_topic_key', 40)->nullable();
                $table->boolean('auto_create_ops_tasks')->default(false);
                $table->boolean('voice_enabled')->default(true);
                $table->json('transcript_json')->nullable();
                $table->text('summary')->nullable();
                $table->json('action_items_json')->nullable();
                $table->text('error_message')->nullable();
                $table->timestamp('summary_sent_to_owner_at')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('ended_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_ea_meetings');
        Schema::dropIfExists('ai_ea_voice_sessions');
    }
};
