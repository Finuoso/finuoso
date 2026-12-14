<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which budget line funds this savings goal: the third twin of
 * debt_accounts.category_id and retirement_accounts.category_id.
 *
 * Without it a goal needing $346.15 a month and a "Transfer to Savings" line
 * budgeting $300 disagreed in silence, because nothing said the one paid for
 * the other. It feeds a derived figure (GoalBudgetReconciler) and is never a
 * contribution override, so a deleted category costs the reconciliation its
 * input and nothing else: there is no live value to freeze, and no
 * AccountLinkReleaser entry is needed.
 *
 * Distinct from target_derivation.params.category_id, which is the budget line
 * a sinking fund is *sized from* (what the goal saves for), not the line that
 * pays into it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('savings_goals', function (Blueprint $table) {
            $table->foreignId('category_id')->nullable()->after('user_id')
                ->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('savings_goals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('category_id');
        });
    }
};
