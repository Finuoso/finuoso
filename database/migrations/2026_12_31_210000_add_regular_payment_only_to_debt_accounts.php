<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A loan the reader pays on schedule and never pays down early: no extra goes
 * to it, and its payment sits on top of the monthly amount for debt. False for
 * every debt already there, so nobody's projection moves. See the
 * regular-payment rule in docs/debt-rules.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('debt_accounts', function (Blueprint $table) {
            $table->boolean('regular_payment_only')->default(false)->after('minimum_payment');
        });
    }

    public function down(): void
    {
        Schema::table('debt_accounts', function (Blueprint $table) {
            $table->dropColumn('regular_payment_only');
        });
    }
};
