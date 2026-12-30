<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('staff_complaints')) {
            return;
        }

        Schema::table('staff_complaints', function (Blueprint $table) {
            if (!Schema::hasColumn('staff_complaints', 'appointment_id')) {
                $table->unsignedBigInteger('appointment_id')->nullable()->after('customer_phone')->index();
            }
            if (!Schema::hasColumn('staff_complaints', 'services_received')) {
                $table->json('services_received')->nullable()->after('service_id');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('staff_complaints')) {
            return;
        }

        Schema::table('staff_complaints', function (Blueprint $table) {
            if (Schema::hasColumn('staff_complaints', 'services_received')) {
                $table->dropColumn('services_received');
            }
            if (Schema::hasColumn('staff_complaints', 'appointment_id')) {
                $table->dropColumn('appointment_id');
            }
        });
    }
};
