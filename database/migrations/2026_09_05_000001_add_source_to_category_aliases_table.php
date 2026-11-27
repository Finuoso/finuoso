<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a remembered mapping came from — a name written in somebody's export,
 * or one of the standard category labels the bundled merchant table answers in.
 *
 * Display only. Both kinds are the same decision ("this foreign name means that
 * category of mine") and both resolve through the same alias tier, which is why
 * they share a table rather than getting one each. What they do not share is a
 * sentence: the Import Memory list is headed "Name in the file", which a
 * standard label is not, and the standard-categories card needs to show its own
 * seventeen without the bank's names mixed in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('category_aliases', function (Blueprint $table) {
            // Every alias that exists today was learned from an import file.
            $table->string('source', 10)->default('file')->after('alias_key');
        });
    }

    public function down(): void
    {
        Schema::table('category_aliases', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};
