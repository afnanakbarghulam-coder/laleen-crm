<?php

use App\Services\Ea\CrmOperationalBible;
use App\Services\Ea\EaExecutiveMemoryService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ea_executive_memories')) {
            return;
        }

        app(EaExecutiveMemoryService::class)->ensureStandingOwnerDirectives();
    }

    public function down(): void
    {
        if (! Schema::hasTable('ea_executive_memories')) {
            return;
        }

        DB::table('ea_executive_memories')
            ->where('subject', CrmOperationalBible::STANDING_NO_SELF_REPORTING_SUBJECT)
            ->delete();
    }
};
