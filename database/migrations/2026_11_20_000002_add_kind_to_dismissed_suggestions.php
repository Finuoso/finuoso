<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two things a reader can refuse about one merchant and one category, and they
 * must not stand in for each other (the remember-proposals half of the
 * suggestion-review rule in docs/bank-sync-rules.md):
 *
 *  - `suggestion` — "do not suggest this category for this payee again", what
 *    every row so far means, honoured by ImportCategoryResolver;
 *  - `rule` — "do not offer to make a rule of this", written by Never on a
 *    Remember these? line. Refusing a rule says nothing about the guess: the
 *    reader may file the payee there by hand every time and want it suggested.
 *
 * The unique key gains the kind. The new index is created *before* the old one
 * is dropped: both lead with user_id, and on MySQL the old one may be the index
 * the user_id foreign key relies on, which it refuses to drop while it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dismissed_suggestions', function (Blueprint $table) {
            $table->string('kind', 16)->default('suggestion')->after('category_id');
        });

        Schema::table('dismissed_suggestions', function (Blueprint $table) {
            $table->unique(['user_id', 'merchant_key', 'category_id', 'kind'], 'dismissed_suggestions_pair_kind_unique');
        });

        Schema::table('dismissed_suggestions', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'merchant_key', 'category_id']);
        });
    }

    public function down(): void
    {
        // A rule refusal has no older home; dropping them is the only way the
        // narrower key can hold again.
        DB::table('dismissed_suggestions')->where('kind', '!=', 'suggestion')->delete();

        Schema::table('dismissed_suggestions', function (Blueprint $table) {
            $table->unique(['user_id', 'merchant_key', 'category_id']);
        });

        Schema::table('dismissed_suggestions', function (Blueprint $table) {
            $table->dropUnique('dismissed_suggestions_pair_kind_unique');
            $table->dropColumn('kind');
        });
    }
};
