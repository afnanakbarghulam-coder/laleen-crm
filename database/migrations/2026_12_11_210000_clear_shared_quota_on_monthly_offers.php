<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('monthly_offers')) {
            return;
        }

        if (Schema::hasColumn('monthly_offers', 'quota_shared_with_offer_id')) {
            DB::table('monthly_offers')
                ->whereNotNull('quota_shared_with_offer_id')
                ->update(['quota_shared_with_offer_id' => null]);
        }

        if (
            Schema::hasColumn('monthly_offers', 'video_status')
            && Schema::hasColumn('monthly_offers', 'ad_creative_status')
        ) {
            $validVideo = ['ready', 'fix_needed', 'to_shoot', 'na'];
            $validAd = ['ready', 'fix_needed', 'to_build', 'na'];

            $rows = DB::table('monthly_offers')->select([
                'id',
                'video_status',
                'videos_done',
                'videos_target',
                'ad_creative_status',
                'ad_creatives_done',
                'ad_creatives_target',
                'channels',
                'channel_strategy',
            ])->get();

            foreach ($rows as $row) {
                $updates = [];
                $vStatus = is_string($row->video_status) ? trim($row->video_status) : '';
                $aStatus = is_string($row->ad_creative_status) ? trim($row->ad_creative_status) : '';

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

                if (! in_array($vStatus, $validVideo, true)) {
                    $vDone = max(0, (int) ($row->videos_done ?? 0));
                    $vTarget = max(0, (int) ($row->videos_target ?? 0));
                    if ($vDone > 0) {
                        $updates['video_status'] = 'ready';
                    } elseif (! $includesPaid && $vTarget === 0) {
                        $updates['video_status'] = 'na';
                    } else {
                        $updates['video_status'] = 'to_shoot';
                    }
                }

                if (! in_array($aStatus, $validAd, true)) {
                    $aDone = max(0, (int) ($row->ad_creatives_done ?? 0));
                    $aTarget = max(0, (int) ($row->ad_creatives_target ?? 0));
                    if ($aDone > 0) {
                        $updates['ad_creative_status'] = 'ready';
                    } elseif (! $includesPaid && $aTarget === 0) {
                        $updates['ad_creative_status'] = 'na';
                    } else {
                        $updates['ad_creative_status'] = 'to_build';
                    }
                }

                if (! empty($updates)) {
                    DB::table('monthly_offers')
                        ->where('id', $row->id)
                        ->update($updates);
                }
            }
        }
    }

    public function down(): void
    {
        // One-time data cleanup; intentionally non-destructive on rollback.
    }
};
