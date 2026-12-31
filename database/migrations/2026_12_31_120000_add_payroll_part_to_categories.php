<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a line comes out of the reader's pay before it reaches them: a tax,
 * or another deduction such as a 401(k) (App\Enums\PayrollPart, the paycheck
 * rule in docs/budget-planner-rules.md).
 *
 * Null for every existing line, and nothing is guessed from its name: a budget
 * of take-home pay holds no such line, and no figure moves until one is marked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->string('payroll_part', 12)->nullable()->after('irregular');
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn('payroll_part');
        });
    }
};
