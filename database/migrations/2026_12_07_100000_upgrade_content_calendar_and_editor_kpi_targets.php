<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Upgrade `social_content_plans` for multi-slot daily video/post planning,
        //    multi-platform JSON toggles, content_type derivation, and on-time tracking.
        if (Schema::hasTable('social_content_plans')) {
            $indexes = Schema::getIndexes('social_content_plans');
            $uniqueWeekDayNames = [];
            $hasCompositeWeekDayIndex = false;

            foreach ($indexes as $idx) {
                $cols = array_values(array_map('strtolower', (array) ($idx['columns'] ?? [])));
                $isWeekDay = $cols === ['week_start_date', 'day_of_week'];
                if ($isWeekDay && !empty($idx['unique']) && empty($idx['primary'])) {
                    $uniqueWeekDayNames[] = (string) $idx['name'];
                }
                if ($isWeekDay && empty($idx['unique'])) {
                    $hasCompositeWeekDayIndex = true;
                }
            }

            Schema::table('social_content_plans', function (Blueprint $table) use ($uniqueWeekDayNames, $hasCompositeWeekDayIndex) {
                foreach ($uniqueWeekDayNames as $uniqueName) {
                    $table->dropUnique($uniqueName);
                }
                if (!$hasCompositeWeekDayIndex) {
                    $table->index(['week_start_date', 'day_of_week'], 'social_content_plans_week_day_index');
                }

                if (!Schema::hasColumn('social_content_plans', 'sort_order')) {
                    $table->unsignedSmallInteger('sort_order')->default(0)->after('day_of_week');
                }
                if (!Schema::hasColumn('social_content_plans', 'platforms')) {
                    $table->json('platforms')->nullable()->after('platform');
                }
                if (!Schema::hasColumn('social_content_plans', 'content_type')) {
                    $table->string('content_type', 32)->nullable()->after('platform');
                }
                if (!Schema::hasColumn('social_content_plans', 'on_time')) {
                    $table->boolean('on_time')->nullable()->default(true)->after('has_offer_link');
                }
            });

            // Non-destructive backfill for `content_type` and `platforms` on existing rows
            DB::table('social_content_plans')
                ->orderBy('id')
                ->chunkById(200, function ($rows) {
                    foreach ($rows as $row) {
                        $updates = [];

                        if (empty($row->content_type)) {
                            $fmt = strtolower(trim((string) ($row->format ?? '')));
                            if ($fmt !== '') {
                                if (str_contains($fmt, 'reel') || str_contains($fmt, 'video') || str_contains($fmt, 'tiktok')) {
                                    $updates['content_type'] = 'video';
                                } elseif (str_contains($fmt, 'carousel')) {
                                    $updates['content_type'] = 'carousel';
                                } elseif (str_contains($fmt, 'story')) {
                                    $updates['content_type'] = 'story';
                                } elseif (str_contains($fmt, 'graphic')) {
                                    $updates['content_type'] = 'graphic';
                                } elseif (str_contains($fmt, 'static') || str_contains($fmt, 'post')) {
                                    $updates['content_type'] = 'static';
                                }
                            } elseif (!empty($row->reel_content)) {
                                $updates['content_type'] = 'video';
                            }
                        }

                        if ($row->platforms === null) {
                            $primary = strtolower(trim((string) ($row->platform ?? '')));
                            if (in_array($primary, ['instagram', 'tiktok', 'facebook'], true)) {
                                $updates['platforms'] = json_encode([$primary]);
                            }
                        }

                        if ($updates !== []) {
                            DB::table('social_content_plans')->where('id', $row->id)->update($updates);
                        }
                    }
                });
        }

        // 2. Decoupled daily 4-Story tracker (`social_daily_story_logs`)
        if (!Schema::hasTable('social_daily_story_logs')) {
            Schema::create('social_daily_story_logs', function (Blueprint $table) {
                $table->id();
                $table->date('date')->index();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedTinyInteger('stories_count')->default(0);
                $table->string('notes', 255)->nullable();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['date', 'user_id'], 'social_daily_story_logs_date_user_unique');
            });
        }

        // 3. Upgrade `social_media_kpi_settings` with monthly video & daily story targets
        if (Schema::hasTable('social_media_kpi_settings')) {
            Schema::table('social_media_kpi_settings', function (Blueprint $table) {
                if (!Schema::hasColumn('social_media_kpi_settings', 'monthly_videos_target')) {
                    $table->unsignedSmallInteger('monthly_videos_target')->default(25)->after('user_id');
                }
                if (!Schema::hasColumn('social_media_kpi_settings', 'daily_stories_target')) {
                    $table->unsignedSmallInteger('daily_stories_target')->default(4)->after('monthly_videos_target');
                }
                if (Schema::hasColumn('social_media_kpi_settings', 'min_offer_stories_per_day')) {
                    $table->unsignedSmallInteger('min_offer_stories_per_day')->nullable()->default(0)->change();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('social_media_kpi_settings')) {
            Schema::table('social_media_kpi_settings', function (Blueprint $table) {
                $cols = array_values(array_filter(
                    ['monthly_videos_target', 'daily_stories_target'],
                    fn (string $c) => Schema::hasColumn('social_media_kpi_settings', $c)
                ));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        Schema::dropIfExists('social_daily_story_logs');

        if (Schema::hasTable('social_content_plans')) {
            Schema::table('social_content_plans', function (Blueprint $table) {
                $cols = array_values(array_filter(
                    ['sort_order', 'platforms'],
                    fn (string $c) => Schema::hasColumn('social_content_plans', $c)
                ));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
