<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('customers')) {
            return;
        }

        Schema::table('customers', function (Blueprint $table) {
            if (!Schema::hasColumn('customers', 'dnd_at')) {
                $col = $table->timestamp('dnd_at')->nullable()->index();
                if (Schema::hasColumn('customers', 'last_retention_contacted_at')) {
                    $col->after('last_retention_contacted_at');
                }
            }

            if (!Schema::hasColumn('customers', 'dnd_reason')) {
                $col = $table->string('dnd_reason', 180)->nullable();
                if (Schema::hasColumn('customers', 'dnd_at')) {
                    $col->after('dnd_at');
                }
            }

            if (!Schema::hasColumn('customers', 'dnd_by_user_id')) {
                $col = $table->foreignId('dnd_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                if (Schema::hasColumn('customers', 'dnd_reason')) {
                    $col->after('dnd_reason');
                }
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('customers')) {
            return;
        }

        Schema::table('customers', function (Blueprint $table) {
            if (Schema::hasColumn('customers', 'dnd_by_user_id')) {
                $table->dropConstrainedForeignId('dnd_by_user_id');
            }
            if (Schema::hasColumn('customers', 'dnd_reason')) {
                $table->dropColumn('dnd_reason');
            }
            if (Schema::hasColumn('customers', 'dnd_at')) {
                if (Schema::hasIndex('customers', 'customers_dnd_at_index')) {
                    $table->dropIndex('customers_dnd_at_index');
                }
                $table->dropColumn('dnd_at');
            }
        });
    }
};
