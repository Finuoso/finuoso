<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A giving plan over more than one budget line — the lines rule in
 * docs/giving-rules.md.
 *
 * `giving_plans.category_id` stays the main line, which takes whatever the others
 * leave, so a plan with one line needs no row here and every existing plan reads
 * as it did. A row is an extra line, or the main line once it has been limited.
 *
 * On an allocation, a null `category_id` is the main line, and `off_line` is
 * money the reader keeps off every line on purpose.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('giving_plan_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('giving_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->string('source', 16);
            $table->decimal('pct', 5, 2)->nullable();
            $table->decimal('amount', 12, 2)->nullable();
            $table->timestamps();

            $table->unique(['giving_plan_id', 'category_id']);
        });

        Schema::table('giving_allocations', function (Blueprint $table) {
            $table->foreignId('category_id')->nullable()->after('cadence')->constrained()->nullOnDelete();
            $table->boolean('off_line')->default(false)->after('category_id');
        });
    }

    public function down(): void
    {
        Schema::table('giving_allocations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('category_id');
            $table->dropColumn('off_line');
        });
        Schema::dropIfExists('giving_plan_lines');
    }
};
