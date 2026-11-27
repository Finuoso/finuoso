<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which budget line funds this retirement account — the twin of
 * debt_accounts.category_id, and nullable for the same reasons plus one of its
 * own.
 *
 * It feeds a derived figure (see RetirementBudgetReconciler) and is never a
 * contribution override, so a deleted category costs the reconciliation its
 * input and nothing else — there is no live value to freeze, which is why this
 * link needs no AccountLinkReleaser entry the way a ledger-account link would.
 *
 * The reason of its own: **an unlinked account is a meaningful state here in a
 * way an untagged debt is not.** A debt minimum is always paid out of cash the
 * budget could see; a pre-tax 401(k) contribution never touches take-home pay
 * at all, so it is invisible to the budget by construction and linking it would
 * be a lie. Null therefore means "the budget does not fund this", not "not
 * filled in yet", and the capacity's netting is scoped to the linked accounts
 * because of it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('retirement_accounts', function (Blueprint $table) {
            $table->foreignId('category_id')->nullable()->after('user_id')
                ->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('retirement_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('category_id');
        });
    }
};
