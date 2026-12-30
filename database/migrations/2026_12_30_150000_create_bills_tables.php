<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bills and subscriptions, and what became of their due dates — the bill rule
 * in docs/bills-rules.md.
 *
 * A bill is an expectation, never a transaction. Its due dates are worked out
 * from `anchor_on` and `frequency` and are not stored: `bill_dates` holds a row
 * only for a date somebody answered (paid, skipped) or changed.
 *
 * `active_from` is the day a paused or ended bill was started again. Dates
 * before it passed while nobody expected them, so none is asked about.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Losing the category or the ledger leaves the bill standing.
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 60);
            $table->string('direction', 8)->default('out');
            $table->decimal('amount', 12, 2);
            $table->boolean('amount_varies')->default(false);
            $table->string('frequency', 16);
            $table->date('anchor_on');
            $table->date('active_from')->nullable();
            $table->date('ends_on')->nullable();
            $table->timestamp('paused_at')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
        });

        Schema::create('bill_dates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bill_id')->constrained()->cascadeOnDelete();
            // The date on the schedule, which stays the row's identity when
            // the bill is due on another day this once (`moved_to`).
            $table->date('due_on');
            $table->string('status', 12);
            $table->date('moved_to')->nullable();
            $table->decimal('amount', 12, 2)->nullable();
            $table->date('paid_on')->nullable();
            $table->timestamps();

            $table->unique(['bill_id', 'due_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_dates');
        Schema::dropIfExists('bills');
    }
};
