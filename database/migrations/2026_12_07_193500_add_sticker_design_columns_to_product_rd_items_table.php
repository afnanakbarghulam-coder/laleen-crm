<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('product_rd_items')) {
            return;
        }

        Schema::table('product_rd_items', function (Blueprint $table) {
            if (!Schema::hasColumn('product_rd_items', 'qatar_sticker_design_path')) {
                $table->string('qatar_sticker_design_path')->nullable()->after('qatar_sticker_status');
            }
            if (!Schema::hasColumn('product_rd_items', 'qatar_sticker_design_name')) {
                $table->string('qatar_sticker_design_name', 255)->nullable()->after('qatar_sticker_design_path');
            }
            if (!Schema::hasColumn('product_rd_items', 'qatar_sticker_design_mime')) {
                $table->string('qatar_sticker_design_mime', 100)->nullable()->after('qatar_sticker_design_name');
            }
            if (!Schema::hasColumn('product_rd_items', 'qatar_sticker_design_uploaded_at')) {
                $table->timestamp('qatar_sticker_design_uploaded_at')->nullable()->after('qatar_sticker_design_mime');
            }

            if (!Schema::hasColumn('product_rd_items', 'pakistan_sticker_design_path')) {
                $table->string('pakistan_sticker_design_path')->nullable()->after('pakistan_sticker_status');
            }
            if (!Schema::hasColumn('product_rd_items', 'pakistan_sticker_design_name')) {
                $table->string('pakistan_sticker_design_name', 255)->nullable()->after('pakistan_sticker_design_path');
            }
            if (!Schema::hasColumn('product_rd_items', 'pakistan_sticker_design_mime')) {
                $table->string('pakistan_sticker_design_mime', 100)->nullable()->after('pakistan_sticker_design_name');
            }
            if (!Schema::hasColumn('product_rd_items', 'pakistan_sticker_design_uploaded_at')) {
                $table->timestamp('pakistan_sticker_design_uploaded_at')->nullable()->after('pakistan_sticker_design_mime');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('product_rd_items')) {
            return;
        }

        Schema::table('product_rd_items', function (Blueprint $table) {
            $columns = array_values(array_filter([
                'qatar_sticker_design_path',
                'qatar_sticker_design_name',
                'qatar_sticker_design_mime',
                'qatar_sticker_design_uploaded_at',
                'pakistan_sticker_design_path',
                'pakistan_sticker_design_name',
                'pakistan_sticker_design_mime',
                'pakistan_sticker_design_uploaded_at',
            ], fn (string $col) => Schema::hasColumn('product_rd_items', $col)));

            if (!empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }
};
