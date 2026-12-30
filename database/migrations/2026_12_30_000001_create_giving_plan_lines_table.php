<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The budget lines a giving plan comes out of, one row each and none of them the
 * main one — the lines rule in docs/giving-rules.md.
 *
 * Each linked plan's one line moves here from `giving_plans.category_id`, and its
 * causes that year point at it. A null `giving_allocations.category_id` is money
 * on no line.
 *
 * `giving_plans.category_id` is left in place and read by nothing, so a rollback
 * to 0.5 still works. ROADMAP.md has dropping it in 0.7.0.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('giving_plan_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('giving_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->string('source', 16);
            $table->decimal('pct', 5, 2)->nullable();
            $table->decimal('amount', 12, 2)->nullable();
            $table->timestamps();

            $table->unique(['giving_plan_id', 'category_id']);
        });

        Schema::table('giving_allocations', function (Blueprint $table) {
            $table->foreignId('category_id')->nullable()->after('cadence')->constrained()->nullOnDelete();
        });

        // A plan read off its budget line keeps following it; any other gives the line all of the plan.
        DB::table('giving_plan_lines')->insertUsing(
            ['user_id', 'giving_plan_id', 'category_id', 'source', 'amount', 'created_at', 'updated_at'],
            DB::table('giving_plans')->whereNotNull('category_id')->select([
                'user_id', 'id', 'category_id',
                DB::raw("case when pool_source = 'budget' then 'budget' else 'rest' end"),
                DB::raw("case when pool_source = 'budget' then pool_amount end"),
                'created_at', 'updated_at',
            ]),
        );

        DB::table('giving_allocations')->update(['category_id' => DB::raw(
            '(select giving_plans.category_id from giving_plans
              where giving_plans.user_id = giving_allocations.user_id and giving_plans.year = giving_allocations.year)'
        )]);
    }

    public function down(): void
    {
        Schema::table('giving_allocations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('category_id');
        });
        Schema::dropIfExists('giving_plan_lines');
    }
};
