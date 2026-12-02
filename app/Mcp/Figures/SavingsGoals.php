<?php

namespace App\Mcp\Figures;

use App\Models\SavingsGoal;
use App\Support\GoalPace;
use App\Support\Money;

/**
 * The savings goals in full, restated: what `financial_snapshot` carries plus
 * the figures the savings page draws from — progress against the time trend,
 * the monthly pace a dated goal needs, what sits past the target, and where a
 * worked-out target came from (docs/savings-goal-rules.md). Every figure is
 * the model's own method; nothing is recomputed here.
 */
class SavingsGoals
{
    /** @return array{goals: list<array<string, mixed>>, finished: list<array<string, mixed>>} */
    public function data(bool $includeFinished): array
    {
        $open = SavingsGoal::forUser()->open()->ordered()->with('accounts')->get();

        return [
            'goals' => $open->map(fn (SavingsGoal $goal) => $this->goal($goal))->values()->all(),
            'finished' => $includeFinished
                ? SavingsGoal::forUser()->closed()->orderByDesc('closed_at')->get()->map(fn (SavingsGoal $goal) => [
                    'name' => $goal->name,
                    'target' => Money::plain($goal->target_amount),
                    'finished_on' => $goal->closed_at->toDateString(),
                    'spent' => $goal->closed_spent === null ? null : Money::plain($goal->closed_spent),
                    'left_over' => Money::plain($goal->closedLeftover()),
                ])->values()->all()
                : [],
        ];
    }

    /** @return array<string, mixed> */
    private function goal(SavingsGoal $goal): array
    {
        $status = $goal->status();
        $pace = GoalPace::for($goal);
        $expected = $goal->expectedProgress();

        return [
            'name' => $goal->name,
            'target' => Money::plain($goal->target_amount),
            'saved' => Money::plain($goal->currentAmount()),
            'progress_pct' => round(100 * $goal->actualProgress(), 1),
            'expected_progress_pct' => $expected === null ? null : round(100 * $expected, 1),
            'status' => $status->value,
            'status_label' => $status->label(),
            'started_on' => $goal->started_on?->toDateString(),
            'target_date' => $goal->target_date?->toDateString(),
            'ongoing' => $goal->isOngoing(),
            'past_target' => Money::plain($goal->pastTargetAmount()),
            'monthly_needed' => $pace === null ? null : Money::plain($pace->monthly),
            'months_left' => $pace?->monthsLeft,
            'linked_accounts' => $goal->accounts->pluck('name')->values()->all(),
            'target_worked_out_from' => $goal->target_source === null ? null : $goal->target_source->label(),
        ];
    }
}
