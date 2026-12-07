<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('social_media_influencer_collabs')) {
            return;
        }

        Schema::table('social_media_influencer_collabs', function (Blueprint $table) {
            if (!Schema::hasColumn('social_media_influencer_collabs', 'brand_aesthetic_fit')) {
                $table->string('brand_aesthetic_fit', 40)->nullable()->after('follower_engagement');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'hair_length')) {
                $table->string('hair_length', 40)->nullable()->after('brand_aesthetic_fit');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'spoken_language')) {
                $table->string('spoken_language', 60)->nullable()->after('hair_length');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'shoot_dress_code')) {
                $table->string('shoot_dress_code', 255)->nullable()->after('spoken_language');
            }
            if (!Schema::hasColumn('social_media_influencer_collabs', 'dress_code_confirmed')) {
                $table->boolean('dress_code_confirmed')->default(false)->after('shoot_dress_code');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('social_media_influencer_collabs')) {
            return;
        }

        Schema::table('social_media_influencer_collabs', function (Blueprint $table) {
            $cols = array_values(array_filter(
                ['brand_aesthetic_fit', 'hair_length', 'spoken_language', 'shoot_dress_code', 'dress_code_confirmed'],
                fn (string $c) => Schema::hasColumn('social_media_influencer_collabs', $c)
            ));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
