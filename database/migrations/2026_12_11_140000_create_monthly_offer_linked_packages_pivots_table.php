<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Recover cleanly from any partial failed run where a table was created before constraint failure
        Schema::dropIfExists('monthly_offer_combo');
        Schema::dropIfExists('monthly_offer_service_freebie_package');

        Schema::create('monthly_offer_service_freebie_package', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('monthly_offer_id');
            $table->unsignedBigInteger('service_freebie_package_id');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->foreign('monthly_offer_id', 'mosfp_offer_fk')
                ->references('id')
                ->on('monthly_offers')
                ->cascadeOnDelete();
            $table->foreign('service_freebie_package_id', 'mosfp_pkg_fk')
                ->references('id')
                ->on('service_freebie_packages')
                ->cascadeOnDelete();
            $table->unique(['monthly_offer_id', 'service_freebie_package_id'], 'mosfp_offer_pkg_uniq');
        });

        Schema::create('monthly_offer_combo', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('monthly_offer_id');
            $table->unsignedBigInteger('combo_id');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->foreign('monthly_offer_id', 'moc_offer_fk')
                ->references('id')
                ->on('monthly_offers')
                ->cascadeOnDelete();
            $table->foreign('combo_id', 'moc_combo_fk')
                ->references('id')
                ->on('combos')
                ->cascadeOnDelete();
            $table->unique(['monthly_offer_id', 'combo_id'], 'moc_offer_combo_uniq');
        });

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
