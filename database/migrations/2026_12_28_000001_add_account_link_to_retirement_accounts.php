<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The ledger a retirement account's balance is drawn from, when the user already
 * tracks the same account there: debt_accounts.account_id's shape. Unique because
 * two retirement accounts on one ledger would count its money twice; nullOnDelete
 * because deleting the ledger must not delete the retirement account, which keeps
 * the ledger's last balance (Account::deleting). No backfill: the app cannot know
 * which existing pairs are the same account, so the user links them. See the
 * ledger link rule in docs/retirement-rules.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('retirement_accounts', function (Blueprint $table) {
            $table->foreignId('account_id')->nullable()->unique()->after('category_id')
                ->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('retirement_accounts', function (Blueprint $table) {
            // In this order: MySQL will not drop an index a foreign key uses,
            // and SQLite will not drop a column an index names.
            $table->dropForeign(['account_id']);
            $table->dropUnique(['account_id']);
            $table->dropColumn('account_id');
        });
    }
};
