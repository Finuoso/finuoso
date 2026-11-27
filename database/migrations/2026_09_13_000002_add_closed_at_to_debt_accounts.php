<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A debt that has been paid off.
 *
 * DebtPlanApplier has always frozen a cleared debt at its `balance_target ?? 0`
 * and refused to delete it, because "whether to remove a paid-off card is the
 * user's call" — but the only call available was Remove. The row went on sitting
 * at the top of the Debts tab (ordered by APR, so a cleared 22.9% card led the
 * list), keeping its stale positive `minimum_payment`, which DebtBudgetReconciler
 * and PaymentCapacityService both still summed into `committed`. This is the
 * column that lets that decision be made.
 *
 * `closed_balance` records what was cleared, so the Finished row can say
 * "$8,400.00 cleared" rather than "$0.00", and so Reopen can put the balance
 * back on a mis-click. It is the only thing close-out overwrites: the minimum,
 * the category link and the account link are all left exactly as they were,
 * which is what makes reopening restore the debt rather than a husk of it.
 *
 * The rest of the feature is scope. A closed debt leaves BuildsDebtContext and
 * therefore leaves every projection, every budget reconciliation and every
 * capacity tier at once. The one deliberate exception is life insurance, which
 * keeps reading closed debts: a paid-off debt's yearStartBalances() is all
 * zeros, which is *true* — the liability is gone — while hiding it would flip an
 * existing debt_payoff line item to a broken-link badge, claiming the row is
 * misconfigured when it is merely finished.
 *
 * See the close-out rule in docs/debt-rules.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('debt_accounts', function (Blueprint $table) {
            $table->timestamp('closed_at')->nullable()->after('pay_by_date');
            $table->decimal('closed_balance', 12, 2)->nullable()->after('closed_at');

            $table->index(['user_id', 'closed_at']);
        });
    }

    public function down(): void
    {
        Schema::table('debt_accounts', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'closed_at']);
            $table->dropColumn(['closed_at', 'closed_balance']);
        });
    }
};
