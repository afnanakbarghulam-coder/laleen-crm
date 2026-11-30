<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('social_media_content_logs')) {
            return;
        }

        Schema::table('social_media_content_logs', function (Blueprint $table) {
            if (!Schema::hasColumn('social_media_content_logs', 'title')) {
                $table->string('title', 180)->nullable()->after('content_type');
            }
            if (!Schema::hasColumn('social_media_content_logs', 'branch')) {
                $table->string('branch', 32)->nullable()->after('title');
            }
            if (!Schema::hasColumn('social_media_content_logs', 'offer_label')) {
                $table->string('offer_label', 180)->nullable()->after('branch');
            }
            if (!Schema::hasColumn('social_media_content_logs', 'delivered_within_48h')) {
                $table->boolean('delivered_within_48h')->default(true)->after('offer_graphics_on_time_error_free');
            }
            if (!Schema::hasColumn('social_media_content_logs', 'zero_error_accuracy')) {
                $table->boolean('zero_error_accuracy')->default(true)->after('delivered_within_48h');
            }
            if (!Schema::hasColumn('social_media_content_logs', 'uploaded_to_crm')) {
                $table->boolean('uploaded_to_crm')->default(false)->after('zero_error_accuracy');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('social_media_content_logs')) {
            return;
        }

        Schema::table('social_media_content_logs', function (Blueprint $table) {
            $cols = array_values(array_filter(
                ['title', 'branch', 'offer_label', 'delivered_within_48h', 'zero_error_accuracy', 'uploaded_to_crm'],
                fn (string $c) => Schema::hasColumn('social_media_content_logs', $c)
            ));

            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
