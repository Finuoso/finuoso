<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A debt's balance as it stood on a day, kept so progress can be read across
 * time — `debt_accounts.balance` is overwritten in place and keeps no past.
 * One row per debt per day: a second save that day replaces the first, which
 * is also what bounds the table's growth. See the progress rule in
 * docs/debt-rules.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('debt_balance_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('debt_account_id')->constrained()->cascadeOnDelete();
            $table->decimal('balance', 12, 2);
            $table->date('read_on');
            $table->string('kind', 16);
            $table->timestamps();

            $table->unique(['debt_account_id', 'read_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('debt_balance_readings');
    }
};
