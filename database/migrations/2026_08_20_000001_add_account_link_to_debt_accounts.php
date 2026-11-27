<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The account link `category_id`'s own migration comment anticipated: a debt
 * whose balance lives in the ledger already, rather than something the user
 * re-types every time it changes. Unique because two debts pointing at the
 * same account would double-count one real balance. nullOnDelete rather than
 * cascading, since deleting the account should not delete the debt it was
 * only ever describing — see AccountLinkReleaser for the frozen-balance path.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('debt_accounts', function (Blueprint $table) {
            $table->foreignId('account_id')->nullable()->unique()->after('category_id')
                ->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('debt_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('account_id');
        });
    }
};
