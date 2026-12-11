<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (app()->runningUnitTests() || app()->environment('testing')) {
            return;
        }

        if (! Schema::hasTable('monthly_offers')) {
            return;
        }

        Artisan::call('offers:sync-december-plan', ['--year' => 2026]);
    }

    public function down(): void
    {
        // Intentionally non-destructive: never delete production monthly offers on rollback.
    }
};
