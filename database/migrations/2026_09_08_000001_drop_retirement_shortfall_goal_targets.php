<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Release the goals whose target was derived from the retirement shortfall.
 *
 * `GoalTargetSource::RetirementShortfall` was removed before 0.1.8 shipped: the
 * retirement planner already owns and maintains the required pot, so a savings
 * goal restating it was a stale copy by construction, and the money it named
 * belongs in a retirement account rather than a cash goal. The reasoning is the
 * derived-target rule in docs/savings-goal-rules.md.
 *
 * **This has to be a data migration rather than nothing.** `savings_goals`
 * carries the source as an Eloquent enum cast, which *throws* on a value the
 * enum no longer declares — so a surviving row does not degrade the way a
 * missing parameter does, it fatals the savings page on read. The write goes
 * through the query builder for exactly that reason: constructing the model to
 * fix the model's own cast is the failure being repaired.
 *
 * The derivation blob goes with the column. `SavingsGoal::isDerived()` reads the
 * column, so leaving the JSON behind would strand a recipe nothing can run and
 * nothing can name, and the pair is written together everywhere else.
 * `target_amount` is untouched — it stays NOT NULL and authoritative, so these
 * goals keep the figure they had and simply become typed goals, which is what
 * they would have been had the source never existed.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('savings_goals')
            ->where('target_source', 'retirement_shortfall')
            ->update([
                'target_source' => null,
                'target_derivation' => null,
            ]);
    }

    /**
     * Deliberately empty. The recipe took no parameters, but it also took its
     * basis from a projection run at a moment that has passed — there is nothing
     * to restore the rows *from*, and re-stamping the column would reintroduce
     * the value that fatals the cast.
     */
    public function down(): void {}
};
