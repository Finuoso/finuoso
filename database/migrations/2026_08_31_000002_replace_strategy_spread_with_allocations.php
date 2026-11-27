<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A strategy says what it *holds*, the way an account already does, and stops
 * saying it in a second vocabulary.
 *
 * `return_spread_pct` was a half-width in percentage points, drawn as a band at
 * expected ± spread. The band was removed in 2026-08 when the Monte Carlo fan
 * replaced it, and the column outlived it in a half-retired state that was worse
 * than dead weight: RetirementStrategy::volatility() quietly returned
 * `return_spread_pct × 3.3` for any strategy carrying one — which is every
 * Custom strategy and no preset, since the controller nulls it otherwise. So the
 * one field the form described as drawing a band was in fact the σ the
 * simulation drew against, through a constant the UI never mentioned.
 *
 * The replacement is the vocabulary the rest of the app already speaks:
 * `allocation` is a stocks/bonds/cash split as JSON behind
 * App\Support\PortfolioAllocation, exactly as retirement_accounts.allocation is,
 * and both the return and the σ follow from it through MarketAssumptions. One
 * stated fact, two derived numbers, no ratio to get quietly wrong.
 *
 * `post_retirement_allocation` is the same split for the pot *after* retirement,
 * and it closes the last place this app inferred risk from a rate. Until now
 * every course read its drawdown σ off RiskProfile::volatilityForReturn() at the
 * post-retirement return — the very inference the allocation rule rejects for
 * accounts, because a curve cannot tell a bond-heavy pot from a stock-heavy one
 * that happens to be assumed at the same rate. Null keeps today's behavior.
 *
 * **No conversion, deliberately.** σ cannot be inverted to a unique mix, so
 * nothing here tries. A Custom strategy keeps its stored `expected_return_pct`,
 * which validation has always required, so its *line* lands exactly where it did;
 * only the width of its fan moves, to whatever volatilityForReturn() says at that
 * rate, until its owner states a mix. That is a visible change and it belongs in
 * the release notes rather than in a guess made on the user's behalf.
 *
 * Note this migration is the point past which the release stops being
 * rollback-safe: the previous controller mass-assigns `return_spread_pct` and
 * would hit an unknown column. Acceptable while `about.prerelease` is true.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('retirement_strategies', function (Blueprint $table) {
            $table->json('allocation')->nullable()->after('expected_return_pct');
            $table->json('post_retirement_allocation')->nullable()->after('post_retirement_return_pct');
        });

        Schema::table('retirement_strategies', function (Blueprint $table) {
            $table->dropColumn('return_spread_pct');
        });
    }

    /**
     * Down restores the column empty rather than reconstructing a spread from a
     * mix. The reverse derivation is available — σ/3.3 — but it would write a
     * figure nobody typed into a column whose whole meaning was "the user said
     * so", and a null there has always been legal.
     */
    public function down(): void
    {
        Schema::table('retirement_strategies', function (Blueprint $table) {
            $table->decimal('return_spread_pct', 7, 4)->nullable()->after('expected_return_pct');
        });

        Schema::table('retirement_strategies', function (Blueprint $table) {
            $table->dropColumn(['allocation', 'post_retirement_allocation']);
        });
    }
};
