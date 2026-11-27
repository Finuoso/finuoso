<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Named, comparable payoff plans.
 *
 * The life-insurance planner needs two levels — a scenario (whose death) and a
 * plan (which coverage answers it) — because a household carries several
 * scenarios at once, each permanently real. Debt has exactly one situation and
 * many possible *responses*, so only the middle level transplants: there is no
 * debt_scenarios table and there should not be one.
 *
 * debt_plan_settings.active_plan_id is the pointer, and a null there is the
 * "Current course" baseline — a choice ("I change nothing"), not missing data,
 * exactly as insurance_scenarios.policy_plan_id's null is the No-coverage
 * baseline. The baseline is rendered from the projection's top-level figures
 * and is deliberately never synthesized into the plan list, which keeps that
 * list a list of real rows.
 *
 * A plan carries *actions* because — unlike an insurance plan, a passive bag of
 * policies — a debt plan changes the debts themselves: a balance transfer moves
 * balance onto a new card and charges a fee for it. `params` is JSON typed by
 * `type`, the dashboard_widgets shape, so a new action kind is one class in
 * app/DebtPlanning/Actions plus one registry line and no migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('debt_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('strategy', 12)->default('avalanche');
            // Absolute monthly figure. Null keeps the plan on the older
            // extra-over-minimums model; the two are alternatives, never summed.
            $table->decimal('monthly_pool', 12, 2)->nullable();
            $table->decimal('extra_payment', 12, 2)->default(0);
            $table->boolean('rollover')->default(true);
            $table->decimal('min_cascade_apr', 7, 4)->default(0);
            $table->text('note')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'name']);
        });

        Schema::create('debt_plan_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('debt_plans')->cascadeOnDelete();
            $table->string('type', 24);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->json('params');
            $table->text('note')->nullable();
            $table->timestamps();
            $table->index(['plan_id', 'sort_order']);
        });

        Schema::table('debt_plan_settings', function (Blueprint $table) {
            $table->foreignId('active_plan_id')->nullable()->after('user_id')
                ->constrained('debt_plans')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('debt_plan_settings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('active_plan_id');
        });

        Schema::dropIfExists('debt_plan_actions');
        Schema::dropIfExists('debt_plans');
    }
};
