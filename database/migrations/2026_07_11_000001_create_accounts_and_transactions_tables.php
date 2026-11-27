<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->unsignedTinyInteger('type');
            $table->string('institution', 60)->nullable();
            $table->decimal('starting_balance', 12)->default(0);
            $table->date('started_on');
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['user_id', 'name']);
            $table->index(['user_id', 'active']);
        });

        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            // Transfers are two cross-linked rows (outflow + inflow); nullOnDelete
            // instead of cascade so removing one leg can't loop — TransferService
            // deletes both legs explicitly.
            $table->foreignId('transfer_id')->nullable()->constrained('transactions')->nullOnDelete();
            $table->date('date');
            $table->string('payee', 120);
            $table->string('memo')->nullable();
            // Signed: inflows positive, outflows negative.
            $table->decimal('amount', 12);
            $table->unsignedTinyInteger('status')->default(1);
            $table->unsignedTinyInteger('source')->default(0);
            $table->string('external_id', 100)->nullable();
            $table->char('fingerprint', 64)->nullable();
            $table->timestamp('imported_at')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'date', 'id']);
            $table->index(['user_id', 'date']);
            $table->index(['account_id', 'fingerprint']);
            $table->index(['user_id', 'category_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
        Schema::dropIfExists('accounts');
    }
};
