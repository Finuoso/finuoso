<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the reader said an investment ledger is not retirement money, so the
 * planner stops asking about it. Null is "never said". There is no "yes" here:
 * that is retirement_accounts.account_id, and a second copy of it could
 * disagree. See the ledger link rule in docs/retirement-rules.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->timestamp('not_for_retirement_at')->nullable()->after('show_in_menu');
        });
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('not_for_retirement_at');
        });
    }
};
