<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row each time a user agreed to how Finuoso uses their bank data, before
 * a connection was made or repaired. A bank data provider can ask to see what a
 * user agreed to (Plaid's End User Data addendum requires a record of it), so
 * the row names the exact wording by version and hash. The consent rule in
 * docs/bank-sync-rules.md.
 *
 * Both keys null on delete rather than cascade: a disconnected or purged
 * connection, and a closed account, leave the record of what was agreed with
 * no link back to the person. Closing the account also erases the address and
 * browser (BankConsent::anonymizeFor()), which leaves the least that still
 * answers "what did the user of this connection agree to".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('bank_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider', 32);
            $table->unsignedSmallInteger('version');
            $table->char('text_hash', 64);
            // Where it was agreed: 'web', the card's own form, or 'console', where
            // the operator running finuoso:bank-connect affirmed the user agreed.
            $table->string('source', 16)->default('web');
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('accepted_at');
            // When the agreement ended: a Disconnect, a ledger purge or a closed
            // account (BankConsent::withdraw()). Null while it stands.
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_consents');
    }
};
