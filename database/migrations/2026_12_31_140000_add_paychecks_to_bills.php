<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paychecks, kept as bills whose money comes in — the paycheck rule in
 * docs/bills-rules.md.
 *
 * `bill_lines` is what a paycheck is made of: gross pay, positive, and each
 * deduction, negative, coming to the bill's own amount, which is the deposit.
 * `second_day` is the other day of the month for something that comes twice a
 * month (31 is the last day). `bill_dates.transaction_id` is the deposit that
 * answered a payday, and one deposit answers one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bills', function (Blueprint $table) {
            $table->unsignedTinyInteger('second_day')->nullable()->after('anchor_on');
        });

        Schema::table('bill_dates', function (Blueprint $table) {
            // Deleting the transaction leaves the date answered.
            $table->foreignId('transaction_id')->nullable()->after('bill_id')->unique()
                ->constrained()->nullOnDelete();
        });

        Schema::create('bill_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bill_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('amount', 12, 2);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_lines');
        Schema::table('bill_dates', function (Blueprint $table) {
            $table->dropForeign(['transaction_id']);
            $table->dropUnique(['transaction_id']);
            $table->dropColumn('transaction_id');
        });
        Schema::table('bills', fn (Blueprint $table) => $table->dropColumn('second_day'));
    }
};
