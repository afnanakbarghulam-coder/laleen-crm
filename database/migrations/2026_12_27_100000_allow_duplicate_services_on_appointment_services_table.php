<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('appointment_services')) {
            return;
        }

        $driver = DB::connection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $indexes = DB::select(
                'SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME
                 FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
                 ORDER BY INDEX_NAME, SEQ_IN_INDEX',
                ['appointment_services']
            );

            $grouped = [];
            foreach ($indexes as $row) {
                $name = (string) $row->INDEX_NAME;
                $grouped[$name]['non_unique'] = (int) $row->NON_UNIQUE;
                $grouped[$name]['columns'][(int) $row->SEQ_IN_INDEX] = (string) $row->COLUMN_NAME;
            }

            $uniqueBlockingIndexes = [];
            $nonUniqueLeadingCols = [];

            foreach ($grouped as $indexName => $meta) {
                if (strtoupper($indexName) === 'PRIMARY') {
                    continue;
                }
                ksort($meta['columns']);
                $cols = array_values($meta['columns']);
                $isUnique = ((int) $meta['non_unique']) === 0;

                if ($isUnique && in_array('appointment_id', $cols, true) && in_array('service_id', $cols, true)) {
                    $uniqueBlockingIndexes[] = $indexName;
                } elseif (! $isUnique && ! empty($cols)) {
                    $nonUniqueLeadingCols[$cols[0]] = true;
                }
            }

            if (! empty($uniqueBlockingIndexes)) {
                // Ensure non-unique foreign-key indexes exist BEFORE dropping any unique index
                // so MySQL never throws "Cannot drop index needed in a foreign key constraint".
                Schema::table('appointment_services', function (Blueprint $table) use ($nonUniqueLeadingCols) {
                    if (empty($nonUniqueLeadingCols['appointment_id'])) {
                        $table->index('appointment_id', 'appointment_services_appointment_id_nonuniq_idx');
                    }
                    if (empty($nonUniqueLeadingCols['service_id'])) {
                        $table->index('service_id', 'appointment_services_service_id_nonuniq_idx');
                    }
                });

                foreach ($uniqueBlockingIndexes as $indexName) {
                    $escaped = str_replace('`', '``', $indexName);
                    DB::statement("ALTER TABLE `appointment_services` DROP INDEX `{$escaped}`");
                }
            }

            return;
        }

        if ($driver === 'sqlite') {
            $indexList = DB::select("PRAGMA index_list('appointment_services')");
            foreach ($indexList as $idx) {
                if ((int) ($idx->unique ?? 0) !== 1) {
                    continue;
                }
                $origin = (string) ($idx->origin ?? '');
                if ($origin === 'pk') {
                    continue;
                }
                $idxName = (string) $idx->name;
                $escaped = str_replace("'", "''", $idxName);
                $cols = array_map(
                    static fn ($c) => (string) $c->name,
                    DB::select("PRAGMA index_info('{$escaped}')")
                );
                if (in_array('appointment_id', $cols, true) && in_array('service_id', $cols, true)) {
                    $quoted = str_replace('"', '""', $idxName);
                    DB::statement("DROP INDEX IF EXISTS \"{$quoted}\"");
                }
            }
        }
    }

    public function down(): void
    {
        // Non-destructive: never re-add a unique constraint that could fail on existing duplicate rows.
    }
};
