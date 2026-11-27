<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The category review's "since you last looked" (the suggestion-review rule in
 * docs/bank-sync-rules.md). A sync files a row silently when a confident tier
 * answers — the bank's own category name, or one of the user's rules — and
 * until now nothing recorded that it had, so nobody was ever shown it.
 *
 * resolved_via is the tier that filed the row, beside suggested_via, the tier
 * that only offered one; null for a row a sync did not file. Rows synced before
 * this column existed stay null, which is why they are not in any review.
 *
 * categories_reviewed_at is the checkpoint: rows a sync filed after it are what
 * the next review shows, and saving a review moves it to the moment that review
 * was drawn. Null means never reviewed, so every recorded row is shown.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('remote_transactions', function (Blueprint $table) {
            $table->string('resolved_via', 16)->nullable()->after('suggested_via');
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->timestamp('categories_reviewed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('remote_transactions', function (Blueprint $table) {
            $table->dropColumn('resolved_via');
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('categories_reviewed_at');
        });
    }
};
