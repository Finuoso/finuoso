<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two transactions the user said are not one card payment, by answering Never
 * in the ledger's review or by unlinking them. A pair rather than a row: the
 * refusal is about these two, and either may still match something else. The
 * card-payment rule is in docs/transfer-rules.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refused_transfer_pairs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('out_transaction_id')->constrained('transactions')->cascadeOnDelete();
            $table->foreignId('in_transaction_id')->constrained('transactions')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['out_transaction_id', 'in_transaction_id'], 'refused_transfer_pairs_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refused_transfer_pairs');
    }
};
