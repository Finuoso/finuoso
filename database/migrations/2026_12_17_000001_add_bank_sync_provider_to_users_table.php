<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The provider this user's new bank connections are made through, when the
 * operator has named one for them. Null, which every row starts as, means the
 * instance's own (`finuoso.bank_sync.provider`), so an install that never sets
 * it behaves as before. The offered-and-served rule in docs/bank-sync-rules.md.
 *
 * On the user rather than user_settings: it is the operator's assignment, like
 * is_admin and suspended_at, not a preference the user picks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('bank_sync_provider', 32)->nullable()->after('suspended_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('bank_sync_provider');
        });
    }
};
