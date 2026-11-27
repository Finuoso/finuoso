<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('insurance_scenarios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->unsignedSmallInteger('start_year');
            $table->unsignedSmallInteger('end_year');
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'name']);
        });

        Schema::create('insurance_line_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('scenario_id')->constrained('insurance_scenarios')->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('kind', 20);
            $table->decimal('base_amount', 12)->default(0);
            $table->decimal('growth_pct', 5)->default(0);
            // Morph-lite link to another record's projection (no DB FK: the
            // service falls back to base×growth when the target is gone)
            $table->string('linked_type', 20)->nullable();
            $table->unsignedBigInteger('linked_id')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['scenario_id', 'kind']);
        });

        Schema::create('insurance_year_overrides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('line_item_id')->constrained('insurance_line_items')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            // NULL amount = note-only cell (a comment on a computed value)
            $table->decimal('amount', 12)->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['line_item_id', 'year']);
        });

        Schema::create('insurance_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('scenario_id')->constrained('insurance_scenarios')->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('insured', 60);
            $table->decimal('coverage_amount', 14);
            $table->unsignedSmallInteger('start_year');
            $table->unsignedSmallInteger('end_year');
            $table->decimal('annual_premium', 12)->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('insurance_policies');
        Schema::dropIfExists('insurance_year_overrides');
        Schema::dropIfExists('insurance_line_items');
        Schema::dropIfExists('insurance_scenarios');
    }
};
