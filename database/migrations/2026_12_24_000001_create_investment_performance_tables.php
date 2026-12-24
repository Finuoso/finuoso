<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The investment performance tool — docs/investment-performance-rules.md.
 *
 * An **account** is a lasting record (a brokerage account, an IRA, a benchmark
 * the others are measured against), and a **month** is what that account did in
 * one calendar month: the balance it ended on and the money that went in and out.
 * A month's starting balance is usually the previous month's ending one, so it is
 * stored only when the user types it (the carried-balance rule).
 *
 * No user is granted the tool here. It is new, and a new tool starts off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('strategy', 80)->nullable();
            $table->boolean('is_benchmark')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'archived_at']);
        });

        Schema::create('performance_months', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('performance_account_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->decimal('starting_balance', 14, 2)->nullable();
            $table->decimal('contributions', 14, 2)->default(0);
            $table->decimal('fees', 14, 2)->default(0);
            $table->decimal('withdrawals', 14, 2)->default(0);
            $table->decimal('ending_balance', 14, 2)->nullable();
            $table->timestamps();

            $table->unique(['performance_account_id', 'year', 'month']);
            $table->index(['user_id', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_months');
        Schema::dropIfExists('performance_accounts');
    }
};
