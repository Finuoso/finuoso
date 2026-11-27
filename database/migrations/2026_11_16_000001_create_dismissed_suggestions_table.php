<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two halves of the ledger's category-suggestion review (the suggestion-review
 * rule in docs/bank-sync-rules.md).
 *
 * `dismissed_suggestions` is the user's "do not suggest this category for this
 * merchant again" — a pair, never a merchant alone, because the answer being
 * refused is one guess and a different guess about the same merchant is a
 * different question. Keyed on App\Support\MerchantNormalizer::key(), the
 * classifier's own notion of "the same merchant", so `COSTCO WHSE #0123` and
 * `COSTCO WHSE #0456` are one dismissal. `payee` is only what the Settings list
 * prints: a key is lowercase and stripped, and a list of those reads as noise.
 *
 * `remote_transactions.suggested_via` is which tier produced the stored
 * suggestion, so the review can say why it is offering it. Null on every row
 * staged before the column existed, which the page reads as no reason given.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dismissed_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->string('merchant_key', 191);
            $table->string('payee');
            $table->timestamps();

            $table->unique(['user_id', 'merchant_key', 'category_id']);
        });

        Schema::table('remote_transactions', function (Blueprint $table) {
            $table->string('suggested_via', 20)->nullable()->after('suggested_category_id');
        });
    }

    public function down(): void
    {
        Schema::table('remote_transactions', function (Blueprint $table) {
            $table->dropColumn('suggested_via');
        });

        Schema::dropIfExists('dismissed_suggestions');
    }
};
