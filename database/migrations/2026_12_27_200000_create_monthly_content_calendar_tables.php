<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Non-destructively add `brand` to existing content calendar tables (defaulting existing rows to laleen_beauty_salon)
        foreach (['social_content_plans', 'social_daily_story_logs', 'social_content_weeks'] as $legacyTable) {
            if (Schema::hasTable($legacyTable) && ! Schema::hasColumn($legacyTable, 'brand')) {
                Schema::table($legacyTable, function (Blueprint $table) {
                    $table->string('brand', 40)->default('laleen_beauty_salon')->index();
                });

                DB::table($legacyTable)
                    ->whereNull('brand')
                    ->orWhere('brand', '')
                    ->update(['brand' => 'laleen_beauty_salon']);
            }
        }

        // 2. Import History Log Table
        if (! Schema::hasTable('content_plan_imports')) {
            Schema::create('content_plan_imports', function (Blueprint $table) {
                $table->id();
                $table->string('brand', 40)->index();
                $table->string('plan_type', 24)->index(); // stories | reels
                $table->string('original_filename', 255);
                $table->date('date_range_start')->nullable();
                $table->date('date_range_end')->nullable();
                $table->unsignedInteger('days_imported')->default(0);
                $table->unsignedInteger('items_imported')->default(0);
                $table->string('import_mode', 24)->default('merge'); // merge | replace
                $table->json('notes')->nullable();
                $table->unsignedBigInteger('uploaded_by')->nullable()->index();
                $table->timestamps();
            });
        }

        // 3. 30-Day Story Plan — Day Header Rows
        if (! Schema::hasTable('monthly_story_days')) {
            Schema::create('monthly_story_days', function (Blueprint $table) {
                $table->id();
                $table->string('brand', 40)->default('laleen_beauty_salon');
                $table->unsignedSmallInteger('day_number')->nullable();
                $table->date('scheduled_date');
                $table->string('phase', 120)->nullable();
                $table->string('theme', 255)->nullable();
                $table->string('stack_code', 120)->nullable();
                $table->string('dm_keyword', 80)->nullable();
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('import_id')->nullable()->index();
                $table->timestamps();

                $table->unique(['brand', 'scheduled_date'], 'msd_brand_date_unique');
                $table->index(['brand', 'day_number'], 'msd_brand_day_idx');
            });
        }

        // 4. 30-Day Story Plan — Individual Story Slots (S1-S5 Salon / S1-S4 Rituals)
        if (! Schema::hasTable('monthly_story_slots')) {
            Schema::create('monthly_story_slots', function (Blueprint $table) {
                $table->id();
                $table->foreignId('monthly_story_day_id')
                    ->constrained('monthly_story_days')
                    ->cascadeOnDelete();
                $table->string('brand', 40)->default('laleen_beauty_salon');
                $table->date('scheduled_date');
                $table->unsignedTinyInteger('slot_number');
                $table->string('scheduled_time', 40)->nullable();
                $table->string('template_code', 80)->nullable();
                $table->text('footage_notes')->nullable();
                $table->text('on_screen_copy')->nullable();
                $table->text('review_or_proof')->nullable();
                $table->text('sticker_or_cta')->nullable();
                $table->string('dm_keyword', 80)->nullable();
                $table->string('phase', 120)->nullable();
                $table->string('status', 24)->default('pending'); // pending | ready | published
                $table->timestamp('published_at')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();

                $table->unique(['monthly_story_day_id', 'slot_number'], 'mss_day_slot_unique');
                $table->index(['brand', 'scheduled_date', 'slot_number'], 'mss_brand_date_slot_idx');
            });
        }

        // 5. 30-Day Reels Posting Plan Items
        if (! Schema::hasTable('monthly_reel_items')) {
            Schema::create('monthly_reel_items', function (Blueprint $table) {
                $table->id();
                $table->string('brand', 40)->default('laleen_beauty_salon');
                $table->unsignedSmallInteger('day_number')->nullable();
                $table->date('scheduled_date');
                $table->string('pillar', 120)->nullable();
                $table->string('service_or_topic', 255)->nullable();
                $table->text('hook_visual')->nullable();
                $table->text('hook_text')->nullable();
                $table->string('asset_filename', 255)->nullable();
                $table->string('branch_scope', 120)->nullable();
                $table->text('caption')->nullable();
                $table->text('hashtags')->nullable();
                $table->string('dm_cta', 255)->nullable();
                $table->text('cover_image_notes')->nullable();
                $table->string('cover_lockup_category', 120)->nullable();
                $table->string('cover_lockup_title', 255)->nullable();
                $table->string('live_url', 2048)->nullable();
                $table->string('status', 24)->default('pending'); // pending | edited | published
                $table->timestamp('published_at')->nullable();
                $table->unsignedBigInteger('import_id')->nullable()->index();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();

                $table->index(['brand', 'scheduled_date'], 'mri_brand_date_idx');
                $table->index(['brand', 'day_number'], 'mri_brand_day_idx');
            });
        }
    }

    public function down(): void
    {
        // Non-destructive rollback: only drop newly introduced tables, preserve legacy tables
        Schema::dropIfExists('monthly_story_slots');
        Schema::dropIfExists('monthly_story_days');
        Schema::dropIfExists('monthly_reel_items');
        Schema::dropIfExists('content_plan_imports');
    }
};
