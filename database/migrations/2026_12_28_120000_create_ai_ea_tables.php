<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Telegram & AI Chief of Staff Singleton Configuration
        if (! Schema::hasTable('telegram_config')) {
            Schema::create('telegram_config', function (Blueprint $table) {
                $table->id();
                $table->bigInteger('owner_chat_id')->nullable();
                $table->bigInteger('hq_group_id')->nullable();
                $table->json('topic_ids')->nullable(); // {old_airport, al_wakrah, chat_leads, content_offers, escalations}
                $table->boolean('bot_enabled')->default(true);
                $table->timestamps();
            });
        }

        // 2. Remote Team & Leadership Telegram Identity Mappings
        if (! Schema::hasTable('ai_ea_staff_mappings')) {
            Schema::create('ai_ea_staff_mappings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('name', 120);
                $table->string('role', 40)->index(); // sales_coordinator, chat_agent, social_editor, b2b_partner, branch_manager, owner
                $table->bigInteger('telegram_user_id')->nullable()->index();
                $table->string('telegram_username', 80)->nullable();
                $table->boolean('active')->default(true);
                $table->timestamps();
            });
        }

        // 3. Accountability Nudges & 2-Strike Escalation Tracker
        if (! Schema::hasTable('ai_ea_nudges')) {
            Schema::create('ai_ea_nudges', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('ops_task_id')->nullable()->index();
                $table->string('category', 40)->index(); // ops_tracker, chat_leads, content_delivery, paid_ads, booking_pipeline
                $table->string('reference_key', 120)->nullable()->index(); // deduplication key for non-ops-task daily nudges
                $table->string('title', 255)->nullable();
                $table->unsignedBigInteger('assigned_staff_id')->nullable()->index(); // FK to ai_ea_staff_mappings.id
                $table->string('topic_key', 40)->nullable()->index(); // old_airport, al_wakrah, chat_leads, content_offers, escalations
                $table->bigInteger('telegram_chat_id')->nullable();
                $table->bigInteger('telegram_message_id')->nullable()->index();
                $table->unsignedTinyInteger('strike_count')->default(0);
                $table->string('status', 40)->default('pending')->index(); // pending, acknowledged, completed_pending_review, verified, escalated
                $table->string('awaiting_reply_type', 32)->nullable(); // remark, eta, blocked
                $table->timestamp('last_nudged_at')->nullable();
                $table->timestamp('escalated_at')->nullable();
                $table->text('review_remark')->nullable();
                $table->timestamps();
            });
        }

        // 4. Gemini & Telegram Interaction Audit + Token Telemetry Logs
        if (! Schema::hasTable('ai_ea_logs')) {
            Schema::create('ai_ea_logs', function (Blueprint $table) {
                $table->id();
                $table->string('direction', 12)->default('out')->index(); // in | out
                $table->string('channel', 24)->default('dm')->index(); // dm | topic | cron
                $table->string('model_used', 80)->nullable()->index();
                $table->text('prompt_summary')->nullable();
                $table->text('response_summary')->nullable();
                $table->unsignedInteger('tokens_in')->default(0);
                $table->unsignedInteger('tokens_out')->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_ea_logs');
        Schema::dropIfExists('ai_ea_nudges');
        Schema::dropIfExists('ai_ea_staff_mappings');
        Schema::dropIfExists('telegram_config');
    }
};
