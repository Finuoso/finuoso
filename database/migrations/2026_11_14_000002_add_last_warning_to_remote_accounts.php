<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the provider last said about one bank account — "sign in to this bank
 * again" — so the card can name the feed it is about. Replaced by every report
 * and cleared by a clean one. The connection's own `last_error` still carries
 * every message; this only says which account. docs/bank-sync-rules.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('remote_accounts', function (Blueprint $table) {
            $table->string('last_warning', 255)->nullable()->after('balance_as_of');
        });
    }

    public function down(): void
    {
        Schema::table('remote_accounts', function (Blueprint $table) {
            $table->dropColumn('last_warning');
        });
    }
};
