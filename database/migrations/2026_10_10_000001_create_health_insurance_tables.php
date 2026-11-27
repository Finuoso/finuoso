<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The health-insurance planner: one comparison per open-enrollment decision,
     * holding the household it covers, the plans on offer and the care the
     * household expects to need. See docs/health-insurance-rules.md.
     *
     * Two shapes are deliberate. A care need reaches its comparison through its
     * member and carries no `comparison_id` of its own, so the two can never
     * disagree. And a plan's cost-share rules are one JSON column keyed by
     * service — a fixed set, edited all at once, holding no ids — while the
     * per-plan price overrides are a child table, because they point at two ids
     * that both the export and the year-to-year copier have to remap.
     */
    public function up(): void
    {
        Schema::create('health_comparisons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->unsignedSmallInteger('plan_year');
            $table->decimal('federal_rate_pct', 5, 2)->default(0);
            $table->decimal('state_rate_pct', 5, 2)->default(0);
            $table->boolean('fica_applies')->default(true);
            $table->unsignedTinyInteger('pay_periods')->default(24);
            $table->boolean('hsa_catch_up')->default(false);
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'name']);
        });

        Schema::create('health_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('comparison_id')->constrained('health_comparisons')->cascadeOnDelete();
            $table->string('name', 60);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['comparison_id', 'name']);
        });

        Schema::create('health_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('comparison_id')->constrained('health_comparisons')->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('plan_type', 8)->default('ppo');
            $table->decimal('premium_per_period', 12, 2)->default(0);
            $table->boolean('premium_pre_tax')->default(true);
            $table->boolean('hsa_eligible')->default(false);

            // In network: the only terms the estimate uses.
            $table->decimal('deductible_individual', 12, 2)->default(0);
            $table->decimal('deductible_family', 12, 2)->default(0);
            $table->boolean('deductible_embedded')->default(true);
            $table->decimal('oop_max_individual', 12, 2)->default(0);
            $table->decimal('oop_max_family', 12, 2)->default(0);
            $table->decimal('coinsurance_pct', 5, 2)->default(0);

            // Out of network: captured so a plan is complete, not yet computed.
            $table->decimal('oon_deductible_individual', 12, 2)->nullable();
            $table->decimal('oon_deductible_family', 12, 2)->nullable();
            $table->decimal('oon_oop_max_individual', 12, 2)->nullable();
            $table->decimal('oon_oop_max_family', 12, 2)->nullable();
            $table->decimal('oon_coinsurance_pct', 5, 2)->nullable();

            $table->decimal('hsa_employee', 12, 2)->default(0);
            $table->decimal('hsa_employer', 12, 2)->default(0);
            $table->boolean('hsa_via_payroll')->default(true);
            $table->string('fsa_kind', 8)->default('none');
            $table->decimal('fsa_election', 12, 2)->default(0);
            $table->decimal('fsa_employer', 12, 2)->default(0);
            $table->decimal('fsa_carryover', 12, 2)->default(0);
            $table->decimal('hra_amount', 12, 2)->default(0);

            $table->json('benefits')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['comparison_id', 'name']);
        });

        Schema::create('health_care_needs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('health_members')->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('service', 24);
            $table->decimal('unit_cost', 12, 2)->default(0);
            $table->unsignedSmallInteger('low_count')->default(0);
            $table->unsignedSmallInteger('medium_count')->default(0);
            $table->unsignedSmallInteger('high_count')->default(0);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->text('note')->nullable();
            $table->timestamps();
        });

        Schema::create('health_need_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('need_id')->constrained('health_care_needs')->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('health_plans')->cascadeOnDelete();
            $table->decimal('unit_cost', 12, 2);
            $table->timestamps();

            $table->unique(['need_id', 'plan_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('health_need_prices');
        Schema::dropIfExists('health_care_needs');
        Schema::dropIfExists('health_plans');
        Schema::dropIfExists('health_members');
        Schema::dropIfExists('health_comparisons');
    }
};
