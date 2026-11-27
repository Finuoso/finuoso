<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A user-authored "if the payee or memo contains this, it's that category" rule,
 * evaluated by App\Support\CategoryRuleMatcher during ledger CSV import. Unlike
 * category_aliases (a locked, write-once-on-import lookup keyed by normalized
 * name equality), a rule's pattern is free text the user edits directly and
 * matches by containment — there is no lookup key to keep unique.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('category_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->string('pattern', 100);
            // App\Enums\RuleMatchField: payee|memo|either
            $table->string('match_field', 10)->default('either');
            // Precedence: rules are tried in ascending order and the first match
            // wins, since two rules can both match one transaction.
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['user_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('category_rules');
    }
};
