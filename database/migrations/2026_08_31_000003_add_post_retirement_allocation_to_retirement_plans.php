<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the pot moves into at retirement, stated as a mix rather than inferred
 * from a rate.
 *
 * The situation is where this belongs, beside retirement_spend_monthly and for
 * the same reason: how the money is invested once it starts coming out is a fact
 * about the life being planned, and every course should inherit it. A strategy
 * that means to change it says so on its own row
 * (retirement_strategies.post_retirement_allocation), the way it already
 * overrides post_retirement_return_pct.
 *
 * One allocation for the whole pot, not one per account, because the accounts
 * merge into a single pot at the retirement date — a withdrawal order across
 * them is a tax question this app does not model, which is also why
 * AllocationShift explicitly does nothing after that date.
 *
 * **Null means "no change at retirement"**, which is exactly what the app
 * assumed before this column existed: RetirementAssumptions::forCurrentCourse()
 * carried the accounts' blended return straight through the retirement date. So
 * this is a no-op for every existing row — the same null-is-the-provenance shape
 * as target_amount and retirement_spend_monthly on this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('retirement_plans', function (Blueprint $table) {
            $table->json('post_retirement_allocation')->nullable()->after('spend_growth_pct');
        });
    }

    public function down(): void
    {
        Schema::table('retirement_plans', function (Blueprint $table) {
            $table->dropColumn('post_retirement_allocation');
        });
    }
};
