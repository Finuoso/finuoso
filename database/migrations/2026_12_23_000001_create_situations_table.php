<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The facts about a person that more than one tool needs, one row per user.
 *
 * Every column is nullable and null means *never said*, which is not the same
 * as no: `has_partner` false and `child_birth_years` [] are answers. `declined`
 * lists the facts the reader asked not to be asked about again.
 *
 * What only the retirement projection reads stays on `retirement_plans`, and
 * that table is untouched, so 0.4.x still runs against this schema after a
 * rollback. `birth_date` is on both: see the birth-date rule in
 * docs/situation-rules.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('situations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->date('birth_date')->nullable();
            $table->boolean('has_partner')->nullable();
            $table->json('child_birth_years')->nullable();
            $table->string('employment', 24)->nullable();
            $table->string('income_pattern', 24)->nullable();
            $table->string('filing_status', 24)->nullable();
            $table->decimal('federal_rate_pct', 5, 2)->nullable();
            $table->decimal('state_rate_pct', 5, 2)->nullable();
            $table->json('declined')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('situations');
    }
};
