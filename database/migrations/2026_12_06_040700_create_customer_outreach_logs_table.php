<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('customer_outreach_logs')) {
            return;
        }

        Schema::create('customer_outreach_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('pipeline', 40);
            $table->string('channel', 24)->default('whatsapp');
            $table->string('outcome', 24);
            $table->timestamp('snooze_until')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['customer_id', 'created_at'], 'outreach_logs_customer_created_idx');
            $table->index(['customer_id', 'snooze_until'], 'outreach_logs_customer_snooze_idx');
            $table->index(['pipeline', 'created_at'], 'outreach_logs_pipeline_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_outreach_logs');
    }
};
