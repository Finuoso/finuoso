<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What kind of account the provider says a bank account is (App\Enums\AccountType),
 * so a ledger made from it is typed right. Null for a provider that does not say,
 * and for a row staged before this, until its next sync.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('remote_accounts', function (Blueprint $table) {
            $table->unsignedTinyInteger('account_type')->nullable()->after('balance_as_of');
        });
    }

    public function down(): void
    {
        Schema::table('remote_accounts', fn (Blueprint $table) => $table->dropColumn('account_type'));
    }
};
