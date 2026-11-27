<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How the comparison's HSA money is invested, as a stocks/bonds/cash split —
 * the multi-year outlay chart's growth rate is read from it through
 * MarketAssumptions, the retirement accounts' footing. Null is the ordinary
 * state and reads as uninvested cash: the only mix that claims no growth the
 * user did not describe.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('health_comparisons', function (Blueprint $table) {
            $table->json('hsa_allocation')->nullable()->after('hsa_catch_up');
        });
    }

    public function down(): void
    {
        Schema::table('health_comparisons', function (Blueprint $table) {
            $table->dropColumn('hsa_allocation');
        });
    }
};
