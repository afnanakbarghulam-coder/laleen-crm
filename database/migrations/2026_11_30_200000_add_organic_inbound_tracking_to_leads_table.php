<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('leads')) {
            Schema::table('leads', function (Blueprint $table) {
                if (!Schema::hasColumn('leads', 'logged_by_user_id')) {
                    $table->foreignId('logged_by_user_id')
                        ->nullable()
                        ->after('assigned_agent_id')
                        ->constrained('users')
                        ->nullOnDelete();
                }

                if (!Schema::hasColumn('leads', 'inbound_qualification_status')) {
                    $table->string('inbound_qualification_status', 32)
                        ->nullable()
                        ->after('source');
                }

                if (!Schema::hasColumn('leads', 'disqualification_reason')) {
                    $table->string('disqualification_reason', 180)
                        ->nullable()
                        ->after('inbound_qualification_status');
                }
            });

            Schema::table('leads', function (Blueprint $table) {
                $table->index(
                    ['source', 'inbound_qualification_status', 'created_at'],
                    'leads_organic_inbound_idx'
                );
            });
        }

        // Grant existing Social Media Editor accounts scoped Leads access cleanly
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'permissions')) {
            $editors = DB::table('users')
                ->where('role', 'social_media_editor')
                ->get(['id', 'permissions']);

            foreach ($editors as $editor) {
                $perms = json_decode((string) $editor->permissions, true);
                if (is_array($perms) && (($perms['leads'] ?? 'none') === 'none')) {
                    $perms['leads'] = 'edit';
                    DB::table('users')
                        ->where('id', $editor->id)
                        ->update(['permissions' => json_encode($perms)]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('leads')) {
            Schema::table('leads', function (Blueprint $table) {
                $table->dropIndex('leads_organic_inbound_idx');

                if (Schema::hasColumn('leads', 'disqualification_reason')) {
                    $table->dropColumn('disqualification_reason');
                }
                if (Schema::hasColumn('leads', 'inbound_qualification_status')) {
                    $table->dropColumn('inbound_qualification_status');
                }
                if (Schema::hasColumn('leads', 'logged_by_user_id')) {
                    $table->dropConstrainedForeignId('logged_by_user_id');
                }
            });
        }
    }
};
