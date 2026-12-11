<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('monthly_offers', function (Blueprint $table) {
            if (! Schema::hasColumn('monthly_offers', 'video_status')) {
                $table->string('video_status', 30)->default('to_shoot')->after('videos_target');
            }
            if (! Schema::hasColumn('monthly_offers', 'video_audit_note')) {
                $table->text('video_audit_note')->nullable()->after('video_status');
            }
            if (! Schema::hasColumn('monthly_offers', 'ad_creative_status')) {
                $table->string('ad_creative_status', 30)->default('to_build')->after('ad_creatives_target');
            }
            if (! Schema::hasColumn('monthly_offers', 'ad_creative_audit_note')) {
                $table->text('ad_creative_audit_note')->nullable()->after('ad_creative_status');
            }
        });

        // Smart backfill without altering any existing counts
        $rows = DB::table('monthly_offers')->select([
            'id',
            'videos_done',
            'videos_target',
            'ad_creatives_done',
            'ad_creatives_target',
            'quota_shared_with_offer_id',
            'channels',
            'channel_strategy',
        ])->get();

        foreach ($rows as $row) {
            $isShared = ! empty($row->quota_shared_with_offer_id);
            $vDone = max(0, (int) ($row->videos_done ?? 0));
            $vTarget = max(0, (int) ($row->videos_target ?? 0));
            $aDone = max(0, (int) ($row->ad_creatives_done ?? 0));
            $aTarget = max(0, (int) ($row->ad_creatives_target ?? 0));

            $includesPaid = false;
            if (is_string($row->channels) && trim($row->channels) !== '') {
                $decoded = json_decode($row->channels, true);
                if (is_array($decoded)) {
                    foreach ($decoded as $ch) {
                        if (strtolower(trim((string) $ch)) === 'paid ads') {
                            $includesPaid = true;
                            break;
                        }
                    }
                }
            } elseif (in_array(strtolower(trim((string) ($row->channel_strategy ?? ''))), ['paid_ad_hero', 'optional_boost', 'paid ad hero', 'optional boost'], true)) {
                $includesPaid = true;
            }

            if ($vDone > 0 && ($vTarget === 0 || $vDone >= $vTarget)) {
                $videoStatus = 'ready';
            } elseif (! $isShared && $vTarget === 0 && $vDone === 0) {
                $videoStatus = 'na';
            } else {
                $videoStatus = 'to_shoot';
            }

            if ($aDone > 0 && ($aTarget === 0 || $aDone >= $aTarget)) {
                $adStatus = 'ready';
            } elseif (! $isShared && ! $includesPaid && $aTarget === 0 && $aDone === 0) {
                $adStatus = 'na';
            } else {
                $adStatus = 'to_build';
            }

            DB::table('monthly_offers')
                ->where('id', $row->id)
                ->update([
                    'video_status' => $videoStatus,
                    'ad_creative_status' => $adStatus,
                ]);
        }
    }

    public function down(): void
    {
        Schema::table('monthly_offers', function (Blueprint $table) {
            $dropCols = [];
            foreach (['video_status', 'video_audit_note', 'ad_creative_status', 'ad_creative_audit_note'] as $col) {
                if (Schema::hasColumn('monthly_offers', $col)) {
                    $dropCols[] = $col;
                }
            }
            if (! empty($dropCols)) {
                $table->dropColumn($dropCols);
            }
        });
    }
};
