<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ea_management_threads')) {
            Schema::create('ea_management_threads', function (Blueprint $table) {
                $table->id();
                $table->foreignId('staff_user_id')->constrained('users')->cascadeOnDelete();
                $table->string('category', 40)->index();
                $table->string('title', 200);
                $table->string('status', 32)->default('action_required')->index();
                $table->string('priority', 20)->default('normal');
                $table->foreignId('related_task_id')->nullable()->constrained('ops_action_items')->nullOnDelete();
                $table->timestamp('due_at')->nullable()->index();
                $table->timestamp('last_ea_message_at')->nullable();
                $table->timestamp('last_staff_reply_at')->nullable();
                $table->timestamp('escalated_at')->nullable();
                $table->text('escalation_reason')->nullable();
                $table->boolean('is_test')->default(false)->index();
                $table->timestamps();

                $table->index(['staff_user_id', 'is_test', 'status'], 'ea_mgmt_threads_staff_test_status_idx');
                $table->index(['is_test', 'status', 'due_at'], 'ea_mgmt_threads_test_status_due_idx');
                $table->index(['is_test', 'category', 'created_at'], 'ea_mgmt_threads_test_cat_created_idx');
            });
        }

        if (! Schema::hasTable('ea_management_messages')) {
            Schema::create('ea_management_messages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('thread_id')->constrained('ea_management_threads')->cascadeOnDelete();
                $table->string('sender_type', 20);
                $table->foreignId('sender_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->text('body');
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->index(['thread_id', 'created_at'], 'ea_mgmt_msgs_thread_created_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ea_management_messages');
        Schema::dropIfExists('ea_management_threads');
    }
};
