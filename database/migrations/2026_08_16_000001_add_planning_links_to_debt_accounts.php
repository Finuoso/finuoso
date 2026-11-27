<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two additions to a debt, both optional and both about *modeling* it better
 * rather than recording it differently.
 *
 * `deferred_interest` marks the promo kind that store and medical cards use:
 * interest is not waived while the promo runs, only *deferred*, and every
 * dollar of it is charged retroactively if the balance is not cleared in time.
 * It is a different product from a 0% APR and the one consumers most often
 * mistake for it, which is why it earns a column rather than a note.
 *
 * `category_id` is which budget line pays this debt. Deliberately nullable and
 * nullOnDelete: it feeds a derived figure (see DebtBudgetReconciler) and is
 * never a payment override, so a deleted category costs the reconciliation its
 * input and nothing else — there is no live value to freeze, which is why this
 * link needs no AccountLinkReleaser entry the way a ledger-account link would.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('debt_accounts', function (Blueprint $table) {
            $table->boolean('deferred_interest')->default(false)->after('promo_ends_on');
            $table->foreignId('category_id')->nullable()->after('user_id')
                ->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('debt_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('category_id');
            $table->dropColumn('deferred_interest');
        });
    }
};
