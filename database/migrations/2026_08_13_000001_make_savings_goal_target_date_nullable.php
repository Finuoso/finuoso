<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A goal with no target date is an *ongoing* one: it tracks a balance
     * against a target with no deadline, so it has a status but no time trend.
     * The mode is derived from the null rather than carried by a boolean, the
     * shape insurance_policies.end_year (null = whole life) and
     * insurance_scenarios.policy_plan_id (null = no coverage) already use.
     *
     * started_on stays NOT NULL and is preserved even while a goal is ongoing,
     * so flipping back to a dated goal restores the anchor it was started from.
     */
    public function up(): void
    {
        Schema::table('savings_goals', function (Blueprint $table) {
            $table->date('target_date')->nullable()->change();
        });
    }

    public function down(): void
    {
        // NOT NULL cannot be reinstated over a null row — it fails under MySQL
        // strict mode and produces a broken rebuild on SQLite — and a goal
        // created as ongoing has no date to restore, so give them one rather
        // than refusing to roll back. A literal date rather than SQL date
        // arithmetic, which is spelt differently in the two drivers and this is
        // a developer-only path.
        DB::table('savings_goals')->whereNull('target_date')
            ->update(['target_date' => now()->addYear()->toDateString()]);

        Schema::table('savings_goals', function (Blueprint $table) {
            $table->date('target_date')->nullable(false)->change();
        });
    }
};
