<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The bill or paycheck a budget item stands for, so a changed price can offer
 * the new figure (the bill-item rule in docs/bills-rules.md). The item's own
 * category says which of a paycheck's lines it is. An item outlives its bill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budget_items', function (Blueprint $table) {
            $table->foreignId('bill_id')->nullable()->after('budget_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('budget_items', function (Blueprint $table) {
            $table->dropForeign(['bill_id']);
            $table->dropColumn('bill_id');
        });
    }
};
