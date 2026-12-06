<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('leads')) {
            return;
        }

        if (!Schema::hasColumn('leads', 'lost_reason')) {
            Schema::table('leads', function (Blueprint $table) {
                $col = $table->string('lost_reason', 100)->nullable();
                if (Schema::hasColumn('leads', 'disqualification_reason')) {
                    $col->after('disqualification_reason');
                }
            });
        }

        $indexes = [
            'phone' => 'leads_phone_index',
            'next_followup_date' => 'leads_next_followup_date_index',
            'needful_done' => 'leads_needful_done_index',
        ];

        foreach ($indexes as $column => $indexName) {
            if (
                Schema::hasColumn('leads', $column)
                && !Schema::hasIndex('leads', $indexName)
                && !Schema::hasIndex('leads', [$column])
            ) {
                Schema::table('leads', function (Blueprint $table) use ($column, $indexName) {
                    $table->index($column, $indexName);
                });
            }
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('leads')) {
            return;
        }

        foreach (['leads_phone_index', 'leads_next_followup_date_index', 'leads_needful_done_index'] as $indexName) {
            if (Schema::hasIndex('leads', $indexName)) {
                Schema::table('leads', function (Blueprint $table) use ($indexName) {
                    $table->dropIndex($indexName);
                });
            }
        }

        if (Schema::hasColumn('leads', 'lost_reason')) {
            Schema::table('leads', function (Blueprint $table) {
                $table->dropColumn('lost_reason');
            });
        }
    }
};
