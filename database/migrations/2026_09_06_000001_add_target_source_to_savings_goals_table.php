<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a savings goal's target amount came from.
 *
 * `target_amount` is **not** touched: it stays NOT NULL and it stays the
 * authoritative figure every existing reader already trusts. That is the whole
 * shape of this feature and the opposite call from
 * retirement_plans.target_amount, where null means "work it out for me". A
 * retirement target has one derivation and one consumer; a savings target has
 * several derivations and eight consumers, one of which (PaymentCapacityService,
 * through pastTargetAmount()/committedAmount()) bands the debt advisor's payment
 * axis. A target that moved on its own would move all of them every time the
 * user had an expensive month. See the derived-target rule in
 * docs/savings-goal-rules.md.
 *
 * So the derivation is a recipe stored *beside* the figure, never a resolver in
 * front of it — the figure-plus-working pair retirement spend and the debt
 * charge forecast both use.
 *
 * `target_source` is its own column rather than a key inside the JSON because
 * it has to be **queryable**. docs/guidance-catalog.md §8 names the missing
 * datum outright — "Which goal is the emergency fund. 3.8 and 7.6 have to infer
 * the buffer from account types rather than intent. A flag on savings_goals
 * would sharpen both." This column is that flag.
 *
 * Null is the provenance, as everywhere else in this app: null means the user
 * typed the number, which is every goal that exists today.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('savings_goals', function (Blueprint $table) {
            $table->string('target_source', 24)->nullable()->after('target_amount');
            $table->json('target_derivation')->nullable()->after('target_source');
        });
    }

    public function down(): void
    {
        Schema::table('savings_goals', function (Blueprint $table) {
            $table->dropColumn(['target_source', 'target_derivation']);
        });
    }
};
