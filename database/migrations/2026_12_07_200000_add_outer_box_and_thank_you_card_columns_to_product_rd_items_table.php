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
            // Ensure sticker design columns exist (no-op if already migrated)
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

            // Qatar Outer Box & Thank You Card columns
            if (!Schema::hasColumn('product_rd_items', 'qatar_outer_box_status')) {
                $table->string('qatar_outer_box_status', 50)->nullable()->default('pending')->after('qatar_sticker_design_uploaded_at');
            }
            if (!Schema::hasColumn('product_rd_items', 'qatar_thank_you_card_status')) {
                $table->string('qatar_thank_you_card_status', 50)->nullable()->default('pending')->after('qatar_outer_box_status');
            }
            if (!Schema::hasColumn('product_rd_items', 'qatar_thank_you_card_design_path')) {
                $table->string('qatar_thank_you_card_design_path')->nullable()->after('qatar_thank_you_card_status');
            }
            if (!Schema::hasColumn('product_rd_items', 'qatar_thank_you_card_design_name')) {
                $table->string('qatar_thank_you_card_design_name', 255)->nullable()->after('qatar_thank_you_card_design_path');
            }
            if (!Schema::hasColumn('product_rd_items', 'qatar_thank_you_card_design_mime')) {
                $table->string('qatar_thank_you_card_design_mime', 100)->nullable()->after('qatar_thank_you_card_design_name');
            }
            if (!Schema::hasColumn('product_rd_items', 'qatar_thank_you_card_design_uploaded_at')) {
                $table->timestamp('qatar_thank_you_card_design_uploaded_at')->nullable()->after('qatar_thank_you_card_design_mime');
            }

            // Ensure Pakistan sticker design columns exist (no-op if already migrated)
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

            // Pakistan Outer Box & Thank You Card columns
            if (!Schema::hasColumn('product_rd_items', 'pakistan_outer_box_status')) {
                $table->string('pakistan_outer_box_status', 50)->nullable()->default('pending')->after('pakistan_sticker_design_uploaded_at');
            }
            if (!Schema::hasColumn('product_rd_items', 'pakistan_thank_you_card_status')) {
                $table->string('pakistan_thank_you_card_status', 50)->nullable()->default('pending')->after('pakistan_outer_box_status');
            }
            if (!Schema::hasColumn('product_rd_items', 'pakistan_thank_you_card_design_path')) {
                $table->string('pakistan_thank_you_card_design_path')->nullable()->after('pakistan_thank_you_card_status');
            }
            if (!Schema::hasColumn('product_rd_items', 'pakistan_thank_you_card_design_name')) {
                $table->string('pakistan_thank_you_card_design_name', 255)->nullable()->after('pakistan_thank_you_card_design_path');
            }
            if (!Schema::hasColumn('product_rd_items', 'pakistan_thank_you_card_design_mime')) {
                $table->string('pakistan_thank_you_card_design_mime', 100)->nullable()->after('pakistan_thank_you_card_design_name');
            }
            if (!Schema::hasColumn('product_rd_items', 'pakistan_thank_you_card_design_uploaded_at')) {
                $table->timestamp('pakistan_thank_you_card_design_uploaded_at')->nullable()->after('pakistan_thank_you_card_design_mime');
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
                'qatar_outer_box_status',
                'qatar_thank_you_card_status',
                'qatar_thank_you_card_design_path',
                'qatar_thank_you_card_design_name',
                'qatar_thank_you_card_design_mime',
                'qatar_thank_you_card_design_uploaded_at',
                'pakistan_outer_box_status',
                'pakistan_thank_you_card_status',
                'pakistan_thank_you_card_design_path',
                'pakistan_thank_you_card_design_name',
                'pakistan_thank_you_card_design_mime',
                'pakistan_thank_you_card_design_uploaded_at',
            ], fn (string $col) => Schema::hasColumn('product_rd_items', $col)));

            if (!empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }
};
