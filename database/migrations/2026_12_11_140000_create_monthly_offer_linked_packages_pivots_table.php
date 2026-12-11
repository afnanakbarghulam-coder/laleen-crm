<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('monthly_offer_service_freebie_package')) {
            Schema::create('monthly_offer_service_freebie_package', function (Blueprint $table) {
                $table->id();
                $table->foreignId('monthly_offer_id')->constrained('monthly_offers')->cascadeOnDelete();
                $table->foreignId('service_freebie_package_id')->constrained('service_freebie_packages')->cascadeOnDelete();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();

                $table->unique(['monthly_offer_id', 'service_freebie_package_id'], 'mo_sfp_unique');
            });
        }

        if (! Schema::hasTable('monthly_offer_combo')) {
            Schema::create('monthly_offer_combo', function (Blueprint $table) {
                $table->id();
                $table->foreignId('monthly_offer_id')->constrained('monthly_offers')->cascadeOnDelete();
                $table->foreignId('combo_id')->constrained('combos')->cascadeOnDelete();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();

                $table->unique(['monthly_offer_id', 'combo_id'], 'mo_combo_unique');
            });
        }

        $now = now();

        if (Schema::hasTable('monthly_offers') && Schema::hasTable('service_freebie_packages')) {
            $freebieLinks = DB::table('monthly_offers as mo')
                ->join('service_freebie_packages as sfp', 'sfp.id', '=', 'mo.service_freebie_id')
                ->whereNotNull('mo.service_freebie_id')
                ->select(['mo.id as monthly_offer_id', 'mo.service_freebie_id as service_freebie_package_id'])
                ->get();

            if ($freebieLinks->isNotEmpty()) {
                $rows = $freebieLinks->map(fn ($link) => [
                    'monthly_offer_id' => (int) $link->monthly_offer_id,
                    'service_freebie_package_id' => (int) $link->service_freebie_package_id,
                    'sort_order' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all();

                DB::table('monthly_offer_service_freebie_package')->insertOrIgnore($rows);
            }
        }

        if (Schema::hasTable('monthly_offers') && Schema::hasTable('combos')) {
            $comboLinks = DB::table('monthly_offers as mo')
                ->join('combos as c', 'c.id', '=', 'mo.combo_id')
                ->whereNotNull('mo.combo_id')
                ->select(['mo.id as monthly_offer_id', 'mo.combo_id as combo_id'])
                ->get();

            if ($comboLinks->isNotEmpty()) {
                $rows = $comboLinks->map(fn ($link) => [
                    'monthly_offer_id' => (int) $link->monthly_offer_id,
                    'combo_id' => (int) $link->combo_id,
                    'sort_order' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all();

                DB::table('monthly_offer_combo')->insertOrIgnore($rows);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('monthly_offer_combo');
        Schema::dropIfExists('monthly_offer_service_freebie_package');
    }
};
