<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ea_executive_memories')) {
            Schema::create('ea_executive_memories', function (Blueprint $table) {
                $table->id();
                $table->string('category', 40)->index();
                $table->string('subject', 120)->nullable()->index();
                $table->string('content', 300);
                $table->string('source', 32)->default('manual')->index();
                $table->timestamp('expires_at')->nullable()->index();
                $table->boolean('is_active')->default(true)->index();
                $table->timestamps();

                $table->index(['is_active', 'expires_at', 'id'], 'ea_exec_mem_active_exp_id_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ea_executive_memories');
    }
};
