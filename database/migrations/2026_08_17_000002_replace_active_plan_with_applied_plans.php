<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Make active" pointed at a plan and changed nothing else, so the Overview
 * highlighted a row whose figures were already in the comparison table beside
 * it. What it was reaching for is *applying* the plan — the transfer actually
 * made, the lump sum actually paid — which is a write to the debts themselves.
 *
 * So the pointer goes, and two things take its place:
 *
 * - debt_plan_settings grows `strategy` and `monthly_pool`, the two knobs a
 *   plan had and the current course did not. Without them an applied plan's
 *   payment settings have nowhere to land, and the baseline could only ever be
 *   expressed as extra-over-minimums.
 * - debt_plans grows `applied_at`, which is a label rather than a state: an
 *   applied plan stays live, editable and in the comparison table.
 *
 * min_cascade_apr is widened to match debt_plans' own column (7,4, which is
 * also what DebtPlanSetting casts it as) — a plan's gate could not otherwise
 * survive the transplant intact.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('debt_plan_settings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('active_plan_id');
        });

        Schema::table('debt_plan_settings', function (Blueprint $table) {
            $table->string('strategy', 12)->default('avalanche')->after('user_id');
            $table->decimal('monthly_pool', 12, 2)->nullable()->after('strategy');
        });

        Schema::table('debt_plans', function (Blueprint $table) {
            $table->timestamp('applied_at')->nullable()->after('note');
        });

        // Separately, and only where the driver supports it: SQLite rebuilds
        // the table for a change() and loses nothing here, MySQL widens in
        // place. Both are safe because 5,2 values all fit inside 7,4.
        Schema::table('debt_plan_settings', function (Blueprint $table) {
            $table->decimal('min_cascade_apr', 7, 4)->default(0)->change();
        });
    }

    public function down(): void
    {
        Schema::table('debt_plans', function (Blueprint $table) {
            $table->dropColumn('applied_at');
        });

        Schema::table('debt_plan_settings', function (Blueprint $table) {
            $table->dropColumn(['strategy', 'monthly_pool']);
            $table->decimal('min_cascade_apr', 5, 2)->default(0)->change();
        });

        Schema::table('debt_plan_settings', function (Blueprint $table) {
            $table->foreignId('active_plan_id')->nullable()->after('user_id')
                ->constrained('debt_plans')->nullOnDelete();
        });
    }
};
