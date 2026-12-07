<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_rd_orders')) {
            return;
        }

        Schema::create('product_rd_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_rd_item_id')
                ->nullable()
                ->constrained('product_rd_items')
                ->nullOnDelete();
            $table->string('market', 16)->nullable();
            $table->string('component_type', 40);
            $table->string('supplier_name', 150)->nullable();
            $table->unsignedInteger('quantity')->default(1);
            $table->string('currency', 10)->default('PKR');
            $table->decimal('total_cost', 12, 2)->default(0);
            $table->decimal('unit_cost', 12, 4)->default(0);
            $table->decimal('amount_paid', 12, 2)->default(0);
            $table->string('status', 30)->default('quoted');
            $table->date('order_date')->nullable();
            $table->string('notes', 255)->nullable();
            $table->string('receipt_path')->nullable();
            $table->string('receipt_name', 255)->nullable();
            $table->string('receipt_mime', 100)->nullable();
            $table->timestamp('receipt_uploaded_at')->nullable();
            $table->timestamps();

            $table->index(['product_rd_item_id', 'market'], 'prd_orders_item_market_idx');
            $table->index('currency');
            $table->index('status');
            $table->index('order_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_rd_orders');
    }
};
