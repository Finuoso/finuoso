<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The retirement target stops being a number the user has to invent.
 *
 * It is derived now — the pot the drawdown needs at the retirement date for the
 * money to reach life expectancy, which falls out of the spend figure, the
 * horizon, the returns and the milestones the app already stores. Null means
 * *work it out for me*; a value means *this is my own figure*, the exact shape
 * retirement_spend_monthly already uses on this table, so no provenance column
 * is needed. Null is the provenance.
 *
 * Every existing value is cleared, and that is the point of the change rather
 * than a side effect of it. The column had no nullable state, so the situation
 * form defaulted it to a hard-coded 1,000,000 and nothing in the planner ever
 * revised it; the stored figures are that default, the factory's random one and
 * the seeder's 1,500,000. Leaving them in place would leave every user measured
 * against the same unsourced number the derivation exists to replace. Anyone
 * who did mean their figure types it again once, and it then survives.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('retirement_plans', function (Blueprint $table) {
            $table->decimal('target_amount', 14, 2)->nullable()->change();
        });

        DB::table('retirement_plans')->update(['target_amount' => null]);
    }

    /**
     * Down restores the constraint, not the figures — they are gone and this
     * migration is why. The old form's own default stands in, which is what the
     * cleared rows held in all but a handful of cases anyway.
     */
    public function down(): void
    {
        DB::table('retirement_plans')->whereNull('target_amount')->update(['target_amount' => 1000000]);

        Schema::table('retirement_plans', function (Blueprint $table) {
            $table->decimal('target_amount', 14, 2)->nullable(false)->change();
        });
    }
};
