<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The day a ledger's starting balance was stated for, kept apart from
 * `started_on`, which moves back as older rows are taken out of that balance:
 * the opening-balance rule in docs/bank-sync-rules.md. A ledger whose start had
 * already moved gets the moved date, since the original was never recorded.
 *
 * Nullable, and null reads as `started_on` (Account::balanceStatedOn()), which is
 * what this writes. So an export from before the column restores as the account
 * was, and a release rolled back past this one can still create a ledger.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->date('balance_as_of')->nullable()->after('started_on');
        });

        DB::table('accounts')->update(['balance_as_of' => DB::raw('started_on')]);
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('balance_as_of');
        });
    }
};
