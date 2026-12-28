<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('monthly_content_plan_blueprints')) {
            return;
        }

        Schema::create('monthly_content_plan_blueprints', function (Blueprint $table) {
            $table->id();
            $table->string('brand', 40)->index();
            $table->string('plan_type', 20)->index(); // 'reels' | 'stories'
            $table->date('date_from')->nullable();
            $table->date('date_to')->nullable();
            $table->string('month_key', 7)->nullable()->index(); // e.g. '2026-12'
            $table->unsignedBigInteger('import_id')->nullable()->index();
            $table->string('title', 255)->nullable();
            $table->string('subtitle', 500)->nullable();
            $table->text('compliance_standard')->nullable();
            $table->text('campaign_banner')->nullable();
            $table->json('pillar_architecture')->nullable();
            $table->json('editorial_moodboard')->nullable();
            $table->json('weekly_master_rotation')->nullable();
            $table->json('weekly_themes')->nullable();
            $table->json('template_reference')->nullable();
            $table->string('source_pdf_path', 500)->nullable();
            $table->string('source_pdf_filename', 255)->nullable();
            $table->string('visual_reference_image_path', 500)->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->index(['brand', 'plan_type', 'month_key'], 'mcpb_brand_type_month_idx');
            $table->index(['brand', 'plan_type', 'date_from', 'date_to'], 'mcpb_brand_type_range_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('monthly_content_plan_blueprints');
    }
};
