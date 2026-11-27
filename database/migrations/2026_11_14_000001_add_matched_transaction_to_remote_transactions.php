<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which ledger row a held bank row was flagged against, so the review page can
 * show the pair instead of a count. Null for a row held before this column
 * existed (the page works the match out again) and once that ledger row is
 * deleted. The held-review rule in docs/bank-sync-rules.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('remote_transactions', function (Blueprint $table) {
            $table->foreignId('matched_transaction_id')->nullable()->after('transaction_id')
                ->constrained('transactions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('remote_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('matched_transaction_id');
        });
    }
};
