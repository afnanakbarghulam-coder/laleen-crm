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
            if (! Schema::hasColumn('monthly_offers', 'channels')) {
                $table->json('channels')->nullable()->after('channel_strategy');
            }
            if (! Schema::hasColumn('monthly_offers', 'service_items')) {
                $table->json('service_items')->nullable()->after('staff_notes');
            }
        });

        // Safe non-destructive backfill from legacy single-value `channel_strategy`
        if (Schema::hasColumn('monthly_offers', 'channels')) {
            $rows = DB::table('monthly_offers')
                ->select(['id', 'channel_strategy', 'channels'])
                ->get();

            foreach ($rows as $row) {
                $existing = $row->channels !== null ? json_decode((string) $row->channels, true) : null;
                if (is_array($existing) && count($existing) > 0) {
                    continue;
                }

                $strategy = strtolower(trim((string) ($row->channel_strategy ?? '')));
                $mapped = match ($strategy) {
                    'paid_ad_hero' => ['Paid ads'],
                    'stories_only' => ['Stories'],
                    'optional_boost' => ['Organic', 'Paid ads'],
                    default => ['Organic'],
                };

                DB::table('monthly_offers')
                    ->where('id', $row->id)
                    ->update(['channels' => json_encode($mapped)]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('monthly_offers', function (Blueprint $table) {
            if (Schema::hasColumn('monthly_offers', 'service_items')) {
                $table->dropColumn('service_items');
            }
            if (Schema::hasColumn('monthly_offers', 'channels')) {
                $table->dropColumn('channels');
            }
        });
    }
};
