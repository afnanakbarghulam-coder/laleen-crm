<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('client_packages')) {
            return;
        }

        Schema::table('client_packages', function (Blueprint $table) {
            if (! Schema::hasColumn('client_packages', 'hold_staff_id')) {
                $table->unsignedBigInteger('hold_staff_id')->nullable()->after('appointment_id');
                $table->foreign('hold_staff_id', 'cp_hold_staff_fk')
                    ->references('id')
                    ->on('staff')
                    ->nullOnDelete();
            }
            if (! Schema::hasColumn('client_packages', 'hold_start_time')) {
                $table->dateTime('hold_start_time')->nullable()->after('hold_staff_id');
            }
            if (! Schema::hasColumn('client_packages', 'hold_duration')) {
                $table->unsignedSmallInteger('hold_duration')->nullable()->after('hold_start_time');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('client_packages')) {
            return;
        }

        Schema::table('client_packages', function (Blueprint $table) {
            if (Schema::hasColumn('client_packages', 'hold_staff_id')) {
                $table->dropForeign('cp_hold_staff_fk');
                $table->dropColumn('hold_staff_id');
            }
            if (Schema::hasColumn('client_packages', 'hold_start_time')) {
                $table->dropColumn('hold_start_time');
            }
            if (Schema::hasColumn('client_packages', 'hold_duration')) {
                $table->dropColumn('hold_duration');
            }
        });
    }
};
