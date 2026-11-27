<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bank sync's three tables — the provider-agnostic staging layer between an
 * aggregator and the ledger. A connection is one credential at one provider; a
 * remote account is what the provider reports and, optionally, the Finuoso
 * account it feeds; a remote transaction is every row the provider has sent,
 * kept whether or not it reached the ledger, because its `external_id` is
 * what stops the next sync bringing it back. See the staging rule in
 * docs/bank-sync-rules.md.
 *
 * Additive only (the 0.2.x patch-line rule in the hosting operator's runbook): no existing
 * table changes shape, so a 0.2.x build runs unchanged against this schema.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 40);
            $table->string('label', 120)->nullable();
            // Encrypted with APP_KEY by the model's cast — text, because the
            // ciphertext is several times the length of what it wraps.
            $table->text('credentials');
            $table->string('status', 20)->default('active');
            $table->timestamp('last_synced_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->timestamp('last_error_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'last_synced_at']);
        });

        Schema::create('remote_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bank_connection_id')->constrained()->cascadeOnDelete();
            $table->string('external_id', 100);
            $table->string('name', 120);
            $table->string('institution', 120)->nullable();
            $table->char('currency', 3)->default('USD');
            $table->decimal('balance', 12, 2)->nullable();
            $table->decimal('available_balance', 12, 2)->nullable();
            $table->timestamp('balance_as_of')->nullable();
            // One remote account feeds at most one ledger, and one ledger is fed
            // by at most one remote account — two feeds into one account would
            // fight over every row's identity.
            $table->foreignId('account_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->date('sync_from')->nullable();
            $table->timestamps();

            $table->unique(['bank_connection_id', 'external_id']);
        });

        Schema::create('remote_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('remote_account_id')->constrained()->cascadeOnDelete();
            $table->string('external_id', 100);
            $table->date('posted_on')->nullable();
            $table->date('transacted_on')->nullable();
            $table->decimal('amount', 12, 2);
            $table->string('payee', 120);
            $table->string('memo', 255)->nullable();
            $table->string('category_hint', 100)->nullable();
            $table->foreignId('suggested_category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->string('state', 20);
            // The ledger row it became. Nulls itself when that row is deleted
            // and the state stays `written`: a deleted synced row stays deleted.
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique(['remote_account_id', 'external_id']);
            $table->index(['remote_account_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('remote_transactions');
        Schema::dropIfExists('remote_accounts');
        Schema::dropIfExists('bank_connections');
    }
};
