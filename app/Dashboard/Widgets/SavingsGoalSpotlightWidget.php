<?php

namespace App\Dashboard\Widgets;

use App\Dashboard\WidgetType;
use App\Models\DashboardWidget;
use App\Models\SavingsGoal;
use App\Services\GoalBudgetReconciler;
use App\Support\CurrentUser;
use App\Support\GoalPace;
use Illuminate\Validation\Rule;

class SavingsGoalSpotlightWidget extends WidgetType
{
    public function key(): string
    {
        return 'savings-goal-spotlight';
    }

    public function label(): string
    {
        return 'Savings Goal Spotlight';
    }

    public function description(): string
    {
        return 'One goal up close: where it stands, and — when it has a target date — '
            .'the monthly amount needed to finish on time.';
    }

    public function settingsRules(): array
    {
        return ['settings.savings_goal_id' => [
            'required', 'integer',
            Rule::exists('savings_goals', 'id')
                ->where('user_id', CurrentUser::id())
                ->whereNull('closed_at'),
        ]];
    }

    public function configField(): ?string
    {
        return 'savings_goal_id';
    }

    /**
     * Open goals only. The paired settingsRules() above has to agree — a closed
     * goal left out of the picker but still passing validation would be
     * selectable by anyone who kept the modal open across a close-out, which is
     * the failure the category-archive entry in ROADMAP.md warns about for
     * exactly this pair of methods.
     */
    public function configOptions(): array
    {
        return SavingsGoal::forUser()->open()->orderBy('name')->pluck('name', 'id')->all();
    }

    public function title(DashboardWidget $widget): string
    {
        $goal = $this->goal($widget);

        return $goal ? 'Goal: '.$goal->name : $this->label();
    }

    public function data(DashboardWidget $widget): array
    {
        $goal = $this->goal($widget);

        if (! $goal) {
            return ['missing' => true, 'finished' => false];
        }

        // A finished goal is not a deleted one, and the difference is the whole
        // of what the card can honestly say: one is "this is gone, remove the
        // widget", the other is "this is done, and the widget is now pointing at
        // history". Branching here rather than scoping goal() costs no extra
        // query and is what lets the partial tell the reader which happened.
        if ($goal->isClosed()) {
            return ['missing' => true, 'finished' => true, 'goal' => $goal];
        }

        $current = $goal->currentAmount();
        $remaining = max(0, round((float) $goal->target_amount - $current, 2));

        // Null for an ongoing goal, a funded one and one whose date has passed —
        // the same answer the goal card on the savings page gives, from the
        // same object.
        $pace = GoalPace::for($goal);

        return [
            'missing' => false,
            'finished' => false,
            'goal' => $goal,
            'current' => $current,
            'remaining' => $remaining,
            'monthly_needed' => $pace?->monthly,
            'months_left' => $pace?->monthsLeft,
            // The goal card's funding sentence, drawn here only when the line
            // falls short: a covered line is no news on a summary.
            'funding' => app(GoalBudgetReconciler::class)->forGoal($goal),
        ];
    }

    private function goal(DashboardWidget $widget): ?SavingsGoal
    {
        return SavingsGoal::forUser()->with('accounts')->find((int) $widget->setting('savings_goal_id'));
    }
}
