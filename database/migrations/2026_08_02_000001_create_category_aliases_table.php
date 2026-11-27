<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remembers "this outside name means that category of mine", so a recurring
 * import from the same bank or spreadsheet only has to be mapped once.
 *
 * Deliberately not scoped to one importer: a name learned from a bank export
 * should resolve in a tracking-worksheet import too, since both are foreign
 * names for the same set of categories.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('category_aliases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            // The raw foreign name, kept for display. Wider than categories.name
            // (40) on purpose — it records someone else's naming, not ours.
            $table->string('alias', 100);
            // App\Support\CategoryMatcher::normalize() output; the lookup key.
            $table->string('alias_key', 100);
            $table->timestamps();

            $table->unique(['user_id', 'alias_key']);
            $table->index(['user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('category_aliases');
    }
};
