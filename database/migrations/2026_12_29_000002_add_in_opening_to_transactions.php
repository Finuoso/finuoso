<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a row's amount was taken out of its ledger's starting balance as it
 * was written, so deleting or correcting it can put the amount back: the
 * opening-balance rule in docs/bank-sync-rules.md. No backfill: the date cannot
 * tell such a row from one the bank posted late, which was in no balance, so
 * rows from before the column keep the behavior they had.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->boolean('in_opening')->default(false)->after('imported_at');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn('in_opening');
        });
    }
};
