<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The giving tool — docs/giving-rules.md.
 *
 * A **cause** is a lasting record (who or what the money goes to), and an
 * **allocation** is what that cause gets in one year, so a cause given to every
 * year is entered once and its history reads down the years. A **plan** is the
 * year's giving pool: the figure, authoritative, with the recipe that produced it
 * stored beside it (the savings-goal derived-target shape).
 *
 * No user is granted the tool here. It is new, and a new tool starts off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('giving_causes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('kind', 16);
            $table->string('note', 255)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'archived_at']);
        });

        Schema::create('giving_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->decimal('pool_amount', 12, 2);
            $table->string('pool_source', 16);
            $table->json('pool_derivation')->nullable();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'year']);
        });

        Schema::create('giving_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('giving_cause_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->string('mode', 8);
            $table->decimal('value', 12, 2);
            $table->string('cadence', 8);
            $table->timestamps();

            $table->unique(['giving_cause_id', 'year']);
            $table->index(['user_id', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('giving_allocations');
        Schema::dropIfExists('giving_plans');
        Schema::dropIfExists('giving_causes');
    }
};
