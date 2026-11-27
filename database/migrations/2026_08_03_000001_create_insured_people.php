<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The insured becomes a record both sides point at. A scenario is the death
     * of one person, so it must count only the policies written on that person —
     * previously every policy in the active plan counted toward every scenario,
     * which silently overstated coverage as soon as a household insured more
     * than one person.
     *
     * Both `insured_id` columns stay nullable. A policy always has an insured in
     * practice, but the backfill cannot prove every legacy row carried a
     * non-blank name, and tightening to NOT NULL rebuilds the table on SQLite —
     * so required-ness is enforced in validation, where this project puts it.
     */
    public function up(): void
    {
        Schema::create('insured_people', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->timestamps();

            $table->unique(['user_id', 'name']);
        });

        // nullOnDelete on both: losing a person must not take coverage history
        // or a whole needs analysis with it.
        Schema::table('insurance_policies', function (Blueprint $table) {
            $table->foreignId('insured_id')->nullable()->after('name')
                ->constrained('insured_people')->nullOnDelete();
        });

        Schema::table('insurance_scenarios', function (Blueprint $table) {
            $table->foreignId('insured_id')->nullable()->after('name')
                ->constrained('insured_people')->nullOnDelete();
        });

        $this->backfill();

        Schema::table('insurance_policies', function (Blueprint $table) {
            $table->dropColumn('insured');
        });
    }

    /**
     * Existing free-text names become people; each scenario inherits whichever
     * person its active plan mostly insures. A scenario with no active plan (or
     * a plan with no policies) has nothing to infer from and stays null — the
     * planner prompts for one rather than guessing.
     */
    private function backfill(): void
    {
        $now = now();

        foreach (DB::table('insurance_policies')->select('user_id', 'insured')->distinct()->get() as $row) {
            $name = trim((string) $row->insured);
            if ($name === '') {
                continue;
            }

            $id = DB::table('insured_people')->insertGetId([
                'user_id' => $row->user_id,
                'name' => mb_substr($name, 0, 60),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('insurance_policies')
                ->where('user_id', $row->user_id)->where('insured', $row->insured)
                ->update(['insured_id' => $id]);
        }

        foreach (DB::table('insurance_scenarios')->whereNotNull('policy_plan_id')->get() as $scenario) {
            $insuredId = DB::table('insurance_policies')
                ->where('plan_id', $scenario->policy_plan_id)
                ->whereNotNull('insured_id')
                ->select('insured_id', DB::raw('count(*) as policy_count'))
                ->groupBy('insured_id')
                ->orderByDesc('policy_count')
                ->orderBy('insured_id')
                ->value('insured_id');

            if ($insuredId !== null) {
                DB::table('insurance_scenarios')->where('id', $scenario->id)->update(['insured_id' => $insuredId]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('insurance_policies', function (Blueprint $table) {
            $table->string('insured', 60)->default('')->after('name');
        });

        foreach (DB::table('insured_people')->get() as $person) {
            DB::table('insurance_policies')->where('insured_id', $person->id)->update(['insured' => $person->name]);
        }

        Schema::table('insurance_policies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('insured_id');
        });
        Schema::table('insurance_scenarios', function (Blueprint $table) {
            $table->dropConstrainedForeignId('insured_id');
        });

        Schema::dropIfExists('insured_people');
    }
};
