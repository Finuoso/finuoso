<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Spouses and split coverage. A comparison stops asking only "which plan
     * should everyone be on?" and can also ask "who should be on which?" — see
     * the coverage-option and tier rules in docs/health-insurance-rules.md.
     *
     * A person is an adult or a child, which is what the coverage tier is read
     * from. A plan may name the person whose employer offers it (its sponsor)
     * and carries a premium per coverage tier; every new tier column is
     * nullable and a blank one falls back up the chain to the old single
     * premium, so a plan entered before this costs exactly what it did.
     *
     * The assignments are a child table rather than JSON on the option for
     * the health_need_prices reason: each points at a member and a plan, and
     * both the export and the year-to-year copier have to remap those ids.
     */
    public function up(): void
    {
        Schema::table('health_members', function (Blueprint $table) {
            $table->string('role', 8)->default('adult')->after('name');
        });

        Schema::table('health_plans', function (Blueprint $table) {
            $table->foreignId('sponsor_member_id')->nullable()->after('comparison_id')
                ->constrained('health_members')->nullOnDelete();
            $table->decimal('premium_employee_spouse', 12, 2)->nullable()->after('premium_per_period');
            $table->decimal('premium_employee_children', 12, 2)->nullable()->after('premium_employee_spouse');
            $table->decimal('premium_family', 12, 2)->nullable()->after('premium_employee_children');
            $table->decimal('spousal_surcharge_per_period', 12, 2)->default(0)->after('premium_family');
        });

        Schema::create('health_coverage_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('comparison_id')->constrained('health_comparisons')->cascadeOnDelete();
            $table->string('name', 60);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['comparison_id', 'name']);
        });

        Schema::create('health_coverage_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('option_id')->constrained('health_coverage_options')->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('health_members')->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('health_plans')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['option_id', 'member_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('health_coverage_assignments');
        Schema::dropIfExists('health_coverage_options');

        Schema::table('health_plans', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sponsor_member_id');
            $table->dropColumn(['premium_employee_spouse', 'premium_employee_children', 'premium_family', 'spousal_surcharge_per_period']);
        });

        Schema::table('health_members', function (Blueprint $table) {
            $table->dropColumn('role');
        });
    }
};
