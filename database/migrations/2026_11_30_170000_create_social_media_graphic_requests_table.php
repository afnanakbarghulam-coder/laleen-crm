<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('social_media_graphic_requests')) {
            return;
        }

        Schema::create('social_media_graphic_requests', function (Blueprint $table) {
            $table->id();
            $table->string('month_key', 7)->index();
            $table->foreignId('specialist_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('service_id')->nullable()->constrained('services')->nullOnDelete();
            $table->string('service_name', 180);
            $table->text('description');
            $table->string('timeframe_label', 40)->nullable();
            $table->timestamp('due_at')->index();
            $table->string('platform', 32)->default('all')->index();
            $table->string('status', 32)->default('pending')->index();
            $table->json('graphic_files')->nullable();
            $table->string('graphic_path', 255)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('delivered_on_time')->nullable();
            $table->boolean('has_revisions')->default(false);
            $table->boolean('error_free')->default(true);
            $table->text('revision_notes')->nullable();
            $table->boolean('uploaded_to_crm')->default(false);
            $table->foreignId('requested_by')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_media_graphic_requests');
    }
};
