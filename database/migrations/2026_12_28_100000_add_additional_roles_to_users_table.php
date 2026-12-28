<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'additional_roles')) {
            Schema::table('users', function (Blueprint $table) {
                $table->json('additional_roles')->nullable()->after('role');
            });
        }
    }

    public function down(): void
    {
        // Intentionally non-destructive in production environments
    }
};
