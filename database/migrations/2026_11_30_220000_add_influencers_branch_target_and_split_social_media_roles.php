<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('social_media_kpi_settings') && !Schema::hasColumn('social_media_kpi_settings', 'influencers_per_branch_target')) {
            Schema::table('social_media_kpi_settings', function (Blueprint $table) {
                $table->unsignedTinyInteger('influencers_per_branch_target')
                    ->default(2)
                    ->after('inbound_queries_target');
            });
        }

        // Align existing Social Media Editor accounts cleanly with the split role model
        // (CRM Leads belongs strictly to Social Media Agent, not Social Media Editor).
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'permissions')) {
            $editors = DB::table('users')
                ->where('role', 'social_media_editor')
                ->get(['id', 'permissions']);

            foreach ($editors as $editor) {
                $perms = json_decode((string) $editor->permissions, true);
                if (is_array($perms) && (($perms['leads'] ?? 'none') !== 'none')) {
                    $perms['leads'] = 'none';
                    DB::table('users')
                        ->where('id', $editor->id)
                        ->update(['permissions' => json_encode($perms)]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('social_media_kpi_settings') && Schema::hasColumn('social_media_kpi_settings', 'influencers_per_branch_target')) {
            Schema::table('social_media_kpi_settings', function (Blueprint $table) {
                $table->dropColumn('influencers_per_branch_target');
            });
        }
    }
};
