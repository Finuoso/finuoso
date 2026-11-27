<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Policies move out of scenarios into named, reusable "policy plans"
     * (e.g. "Current coverage", "Proposed 20-yr ladder"). A scenario now
     * *references* a plan instead of owning its policies, so several plans
     * can be modeled independently of any needs analysis.
     */
    public function up(): void
    {
        Schema::create('insurance_policy_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'name']);
        });

        Schema::table('insurance_scenarios', function (Blueprint $table) {
            $table->foreignId('policy_plan_id')->nullable()->after('end_year')
                ->constrained('insurance_policy_plans')->nullOnDelete();
        });

        Schema::table('insurance_policies', function (Blueprint $table) {
            $table->foreignId('plan_id')->nullable()->after('scenario_id')
                ->constrained('insurance_policy_plans')->cascadeOnDelete();
        });

        // Each scenario that owned policies gets a plan carrying them, and
        // keeps its coverage by selecting that plan. Scenario names are
        // unique per user, so the derived plan names are too.
        $now = now();
        foreach (DB::table('insurance_scenarios')->orderBy('id')->get() as $scenario) {
            if (! DB::table('insurance_policies')->where('scenario_id', $scenario->id)->exists()) {
                continue;
            }

            $planId = DB::table('insurance_policy_plans')->insertGetId([
                'user_id' => $scenario->user_id,
                'name' => mb_substr($scenario->name.' coverage', -60),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('insurance_policies')->where('scenario_id', $scenario->id)->update(['plan_id' => $planId]);
            DB::table('insurance_scenarios')->where('id', $scenario->id)->update(['policy_plan_id' => $planId]);
        }

        Schema::table('insurance_policies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('scenario_id');
        });
    }

    public function down(): void
    {
        Schema::table('insurance_policies', function (Blueprint $table) {
            $table->foreignId('scenario_id')->nullable()->after('user_id')
                ->constrained('insurance_scenarios')->cascadeOnDelete();
        });

        // Re-home each policy on the first scenario that selects its plan
        foreach (DB::table('insurance_scenarios')->whereNotNull('policy_plan_id')->orderBy('id')->get() as $scenario) {
            DB::table('insurance_policies')
                ->where('plan_id', $scenario->policy_plan_id)->whereNull('scenario_id')
                ->update(['scenario_id' => $scenario->id]);
        }
        DB::table('insurance_policies')->whereNull('scenario_id')->delete();

        Schema::table('insurance_policies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plan_id');
        });
        Schema::table('insurance_scenarios', function (Blueprint $table) {
            $table->dropConstrainedForeignId('policy_plan_id');
        });
        Schema::dropIfExists('insurance_policy_plans');
    }
};
