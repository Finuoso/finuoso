<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bills and paychecks suggested from the ledger (the bill-suggestion rule in
 * docs/bills-rules.md).
 *
 * `bills.merchant_key` is the merchant a bill was suggested from, as
 * App\Support\MerchantNormalizer::key() reads it. The name is the owner's to
 * change and says nothing about what the bank prints.
 *
 * `refused_bill_suggestions` is Not now (`until` a day) and Don't suggest again
 * (`until` null), for a merchant at one frequency, so a yearly charge refused
 * does not silence a monthly one. Not `dismissed_suggestions`, which requires a
 * category.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bills', function (Blueprint $table) {
            $table->string('merchant_key', 191)->nullable()->after('name');
        });

        Schema::create('refused_bill_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('merchant_key', 191);
            $table->string('direction', 8);
            $table->string('frequency', 16);
            $table->string('name');
            $table->date('until')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'merchant_key', 'direction', 'frequency'], 'refused_bill_suggestions_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refused_bill_suggestions');
        Schema::table('bills', fn (Blueprint $table) => $table->dropColumn('merchant_key'));
    }
};
