<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Dated changes to a retirement trajectory — shift to bonds at 60, take
     * Social Security at 67, sell the house in 2038, spend less from 75.
     *
     * **This overturns a decision recorded in
     * 2026_08_19_000002_create_retirement_strategies_table.php**, which says:
     * "There is also no retirement_strategy_actions table. A debt plan is an
     * ordered list of moves against particular debts, which is what earns
     * DebtPlanAction and its registry; a retirement strategy is a handful of
     * scalar assumptions about returns, timing and contribution level."
     *
     * That was true of a planner with no notion of time, and it is why the
     * table below is *not* named retirement_strategy_actions: what changed is
     * not that strategies grew an action list, but that the **situation** grew
     * a timeline, which strategies may extend. Four scalar columns can say "I
     * will earn 6.5%"; nothing in them can say "and from 60, 3.5% on the half I
     * have moved to bonds", which is the question this feature exists for.
     *
     * **The ownership split is the whole design, and it is `strategy_id`.**
     * Null means the row belongs to the situation: a *fact* — a pension, an
     * inheritance, a known expense — which every course must include or the
     * comparison between them is dishonest. That is the same reasoning the
     * spend rule already uses for retirement_spend_monthly ("one figure on the
     * situation, never one per strategy"). A non-null strategy_id means a
     * *proposal*, seen only by that strategy's own series, layered on top of the
     * situation's. Applying a strategy re-parents its milestones to null, which
     * is what makes adopting a plan mean adopting its timeline.
     *
     * `anchor` + `anchor_offset` rather than a stored year: a strategy may move
     * `retirement_age`, and "when I retire" has to move with it. See
     * App\Enums\MilestoneAnchor. The column is `anchor_offset` and not `offset`
     * because OFFSET is reserved in MySQL 8, which CI runs.
     *
     * `params` is opaque JSON typed by `type`, exactly as debt_plan_actions
     * does it, so a new milestone kind ships as one class and one registry line
     * with no migration. Nothing outside App\Retirement\Milestones looks inside
     * the blob.
     */
    public function up(): void
    {
        Schema::create('retirement_milestones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // Null = a fact on the situation, inherited by every course.
            $table->foreignId('strategy_id')->nullable()
                ->constrained('retirement_strategies')->cascadeOnDelete();

            $table->string('type', 24);
            $table->string('anchor', 12)->default('age');
            $table->smallInteger('anchor_offset')->default(0);

            // Ties within one month: "sell the house" then "move the proceeds
            // to bonds" is two milestones at one date and the order matters.
            $table->unsignedSmallInteger('sort_order')->default(0);

            $table->json('params');
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['strategy_id', 'sort_order']);
            $table->index(['user_id', 'strategy_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('retirement_milestones');
    }
};
