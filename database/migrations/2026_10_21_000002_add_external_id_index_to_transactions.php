<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `transactions.external_id` has existed since the ledger did and was written
 * by nothing; bank sync is its first writer. Unique per account, so a sync that
 * somehow raced itself fails loudly rather than writing a row twice. Every
 * existing value is NULL, and both SQLite and MySQL allow any number of NULLs
 * under a unique index, so this cannot fail on existing data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->unique(['account_id', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropUnique(['account_id', 'external_id']);
        });
    }
};
