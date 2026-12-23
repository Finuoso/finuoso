<?php

namespace App\Guidance\Rules;

use App\Enums\CashFlow;
use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\Severity;
use App\Models\Budget;
use App\Models\User;
use App\Services\BudgetSummaryService;
use App\Support\BudgetRemaining;
use App\Support\UserClock;
use Illuminate\Support\Number;

/**
 * This year's budget plans more out than in: Budget Remaining below zero, the
 * figure the planner already paints red. Class B, the plan itself not adding
 * up, so a Warning asked monthly.
 *
 * It reads the plan alone, never what was tracked, so it stays disjoint from
 * over-budget, which is about months that ran past their share. A plan can be
 * short while every month so far came in under, and the other way about.
 *
 * Disjoint from income-not-budgeted by construction: that rule speaks only where
 * no income is budgeted at all, and this one steps aside there. A budget with no
 * income is short by every dollar it spends, and "plans $38,000 more than it
 * brings in" would be the wrong thing to tell someone who has simply not
 * entered their paycheck yet.
 *
 * Only below zero, never in the amber band. A budget with a few dollars left is
 * one that has given every dollar a job, which is what many readers are aiming
 * for, so speaking there would fail the honesty test.
 */
class BudgetOverAllocatedRule extends GuidanceRule
{
    public function __construct(private BudgetSummaryService $summary) {}

    public function key(): string
    {
        return 'budget-over-allocated';
    }

    public function label(): string
    {
        return 'Budget plans more out than in';
    }

    public function helpKey(): ?string
    {
        return 'budget-planner';
    }

    public function description(): string
    {
        return 'Whether this year\'s budget spends and saves more than it expects to come in.';
    }

    public function priority(): int
    {
        return 22;
    }

    public function cadence(): Cadence
    {
        return Cadence::Monthly;
    }

    public function dormantReason(User $user): ?string
    {
        $year = (int) UserClock::today()->year;

        return Budget::forUser()->where('year', $year)->doesntExist()
            ? "once {$year} has a budget"
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $year = (int) UserClock::today()->year;
        $cashFlows = $this->summary->totalsForYear($year)['cashFlows'];

        // income-not-budgeted's case; see the class docblock.
        if (round((float) ($cashFlows[CashFlow::Income->value] ?? 0), 2) <= 0.0) {
            return null;
        }

        $remaining = BudgetRemaining::of($cashFlows);

        if ($remaining >= 0) {
            return null;
        }

        $short = abs($remaining);

        return new Nudge(
            key: $this->key(),
            title: "Your {$year} budget plans ".Number::currency($short, precision: 0).' more out than in',
            body: 'Across the year, what you plan to spend and set aside comes to '
                .Number::currency($short).' more than you expect to come in. Trim a line, or add '
                .'income you have left out, until Budget Remaining is back at zero or above.',
            ctaLabel: "Open the {$year} budget",
            // The year is explicit, CreateBudgetRule's reason: a bare /budget
            // follows the remembered year, which may not be this one.
            ctaUrl: route('budget.index', ['year' => $year]),
            severity: Severity::Warning,
            context: ['year' => $year, 'remaining' => $remaining],
        );
    }
}
