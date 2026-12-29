<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a budget figure is the first-run setup's typed guess, still untouched.
 * The next-year wizard may replace a year made only of these (the placeholder
 * rule in docs/budget-planner-rules.md); the first change to a row's amount, by
 * any writer, makes it an ordinary figure (Budget::saving). No backfill: rows
 * written before this column existed may have been edited since, so they stay
 * ordinary figures.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budgets', function (Blueprint $table) {
            $table->boolean('placeholder')->default(false)->after('note');
        });
    }

    public function down(): void
    {
        Schema::table('budgets', function (Blueprint $table) {
            $table->dropColumn('placeholder');
        });
    }
};
