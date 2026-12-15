<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A comparison's income tax rates are asked for, not assumed.
 *
 * They defaulted to 0, which reads every pre-tax premium, HSA and FSA dollar
 * as saving no income tax and is indistinguishable from an answer. Null is
 * now "not answered yet", and the Overview asks for both until they are.
 * A comparison with both at 0 was almost certainly never answered — the facts
 * line already called it "no tax rates set" — so it becomes unanswered too;
 * a deliberate 0 state rate beside a federal one is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('health_comparisons', function (Blueprint $table) {
            $table->decimal('federal_rate_pct', 5, 2)->nullable()->default(null)->change();
            $table->decimal('state_rate_pct', 5, 2)->nullable()->default(null)->change();
        });

        DB::table('health_comparisons')
            ->where('federal_rate_pct', 0)
            ->where('state_rate_pct', 0)
            ->update(['federal_rate_pct' => null, 'state_rate_pct' => null]);
    }

    public function down(): void
    {
        DB::table('health_comparisons')->whereNull('federal_rate_pct')->update(['federal_rate_pct' => 0]);
        DB::table('health_comparisons')->whereNull('state_rate_pct')->update(['state_rate_pct' => 0]);

        Schema::table('health_comparisons', function (Blueprint $table) {
            $table->decimal('federal_rate_pct', 5, 2)->default(0)->nullable(false)->change();
            $table->decimal('state_rate_pct', 5, 2)->default(0)->nullable(false)->change();
        });
    }
};
