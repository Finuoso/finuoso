<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Named retirement strategies — the retirement analogue of debt_plans.
     *
     * Shaped on that table deliberately, including unique[user_id, name] and
     * applied_at, because the debt plans rule's conclusion transfers whole:
     * there is **no active-strategy pointer**. A strategy is a proposal until
     * it is applied, applying writes its figures onto the real records, and the
     * applied strategy stays live, editable and in the comparison. A pointer
     * would let a chosen strategy and the actual accounts drift apart while the
     * page insisted they agreed.
     *
     * One level, not two. Insurance needs scenario × plan because a scenario is
     * permanently real (whose death) and a plan answers it. Retirement, like
     * debt, is one person's one trajectory with several possible responses, so
     * retirement_plans is the implicit scenario and this table is the responses.
     * There is deliberately no retirement_scenarios table.
     *
     * There is also no retirement_strategy_actions table. A debt plan is an
     * ordered list of moves against particular debts, which is what earns
     * DebtPlanAction and its registry; a retirement strategy is a handful of
     * scalar assumptions about returns, timing and contribution level. Giving
     * it an action list would buy a registry, a validation seam and a sort
     * order to model what four columns already say.
     *
     * Every nullable column below means "inherit" — from the risk profile, or
     * from the situation in retirement_plans. That is what lets a preset
     * strategy carry no numbers of its own and a Custom one carry all of them,
     * with no branching in the projector: it reads the override, and falls back
     * when it is null.
     */
    public function up(): void
    {
        Schema::create('retirement_strategies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('risk_profile', 16)->default('moderate');

            // Null unless risk_profile is 'custom', where they are required.
            // decimal(7,4) is the app-wide rate precision set by the widening
            // migration; spread is a half-width in percentage points, not a
            // multiplier, so it shares that precision rather than inventing one.
            $table->decimal('expected_return_pct', 7, 4)->nullable();
            $table->decimal('return_spread_pct', 7, 4)->nullable();
            $table->decimal('post_retirement_return_pct', 7, 4)->nullable();

            // Null = the situation's target_retirement_age. A strategy that
            // moves the date is the most consequential thing one can say, and
            // it has to move the whole curve — which is why each series carries
            // its own retirement index rather than sharing the page's.
            $table->unsignedTinyInteger('retirement_age')->nullable();

            // Null = whatever the accounts currently add up to. Stored so a
            // strategy can *suggest* a contribution level, rendered as a marker
            // on the axis; it never pins the series, since every course being
            // drawn at the same monthly figure is what makes them comparable.
            $table->decimal('monthly_contribution', 12, 2)->nullable();

            $table->text('note')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('retirement_strategies');
    }
};
