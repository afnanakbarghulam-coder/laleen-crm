<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ea_management_threads') && ! Schema::hasColumn('ea_management_threads', 'idempotency_key')) {
            Schema::table('ea_management_threads', function (Blueprint $table) {
                $table->string('idempotency_key', 120)->nullable()->after('related_task_id')->index('ea_mgmt_threads_idempotency_idx');
                $table->index(['idempotency_key', 'staff_user_id', 'is_test'], 'ea_mgmt_threads_idemp_staff_test_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ea_management_threads') && Schema::hasColumn('ea_management_threads', 'idempotency_key')) {
            Schema::table('ea_management_threads', function (Blueprint $table) {
                $table->dropIndex('ea_mgmt_threads_idemp_staff_test_idx');
                $table->dropIndex('ea_mgmt_threads_idempotency_idx');
                $table->dropColumn('idempotency_key');
            });
        }
    }
};
