<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the retirement singleton was missing to model the far side of the
     * retirement date.
     *
     * retirement_plans stays the user_id-unique row it has always been. Its
     * meaning widens rather than changes: it was "my target", it is now "my
     * situation" — the analogue of debt_plan_settings as the current course,
     * against which every named strategy is a proposal.
     *
     * life_expectancy is the input ROADMAP names as the blocker for a real
     * decumulation model ("would need a life-expectancy input the app does not
     * have"). A drawdown with no horizon cannot answer the only question worth
     * asking of it — whether the money outlasts the person. 90 as the default
     * because planning to a median is planning to run out half the time.
     *
     * retirement_spend_monthly is nullable rather than zero-defaulted, and the
     * distinction is load-bearing: null means "never estimated" and lights a
     * guidance nudge, while 0 would mean "I intend to spend nothing", which is
     * a claim no one makes and which would draw a flat, never-depleting curve
     * that looks like a working projection.
     *
     * spend_growth_pct keeps the withdrawal series a *growing* annuity. Flat
     * nominal spend across thirty years understates the need badly — the same
     * error the insurance COLA entry in ROADMAP describes for drawdown income.
     * 2.5 is a long-run inflation assumption, and it is a column rather than a
     * constant so it can be argued with.
     *
     * spend_derivation stores how the figure was reached, not just the figure,
     * so the guided modal reopens where it left off and a guidance rule can
     * notice the derivation has gone stale. Plain arrays and scalars only, read
     * back through a tolerant value object in the manner of
     * GuidanceSnapshot::fromArray() — a blob written by one release must never
     * throw in the next.
     */
    public function up(): void
    {
        Schema::table('retirement_plans', function (Blueprint $table) {
            $table->unsignedTinyInteger('life_expectancy')->default(90)->after('target_retirement_age');
            $table->decimal('retirement_spend_monthly', 12, 2)->nullable()->after('target_amount');
            $table->decimal('spend_growth_pct', 7, 4)->default(2.5)->after('retirement_spend_monthly');
            $table->json('spend_derivation')->nullable()->after('spend_growth_pct');
        });
    }

    public function down(): void
    {
        Schema::table('retirement_plans', function (Blueprint $table) {
            $table->dropColumn([
                'life_expectancy',
                'retirement_spend_monthly',
                'spend_growth_pct',
                'spend_derivation',
            ]);
        });
    }
};
