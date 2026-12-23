<?php

namespace App\Guidance\Rules;

use App\Enums\CashFlow;
use App\Enums\CashFlowTerms;
use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\Budget;
use App\Models\User;
use App\Services\BudgetSummaryService;
use App\Support\UserClock;

/**
 * This year's budget spends money and expects none to come in. Class A, data
 * missing: without income, Budget Remaining reads as short by every dollar
 * planned, and the reports, the forecast and the savings rate have nothing to
 * measure against.
 *
 * Disjoint from budget-over-allocated, which steps aside exactly here; see its
 * docblock. Only spending counts as the evidence, not a transfer alone, because
 * a budget holding only a savings transfer is someone trying the planner out.
 *
 * Annually, the class-A cadence for a question asked of each year: a reader who
 * budgets only their spending, on purpose, answers it once for the year.
 */
class IncomeNotBudgetedRule extends GuidanceRule
{
    public function __construct(private BudgetSummaryService $summary) {}

    public function key(): string
    {
        return 'income-not-budgeted';
    }

    public function label(): string
    {
        return 'No income in the budget';
    }

    public function helpKey(): ?string
    {
        return 'budget-planner';
    }

    public function description(): string
    {
        return 'Whether this year\'s budget says what you expect to come in as well as what goes out.';
    }

    public function priority(): int
    {
        return 21;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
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

        $income = round((float) ($cashFlows[CashFlow::Income->value] ?? 0), 2);
        $spending = round((float) ($cashFlows[CashFlow::Expense->value] ?? 0), 2);

        if ($income > 0 || $spending <= 0) {
            return null;
        }

        // From the user handed in rather than CurrentUser, so the weekly digest's
        // reader gets their own wording too (the cash-flow wording rule).
        $section = ($user->settings->cash_flow_terms ?? CashFlowTerms::CashInOut)->heading(CashFlow::Income);

        return new Nudge(
            key: $this->key(),
            title: "Your {$year} budget has no income in it",
            body: "Your {$year} budget plans what goes out but nothing coming in, so Budget Remaining "
                ."counts every dollar as short. Add what you expect to earn under {$section}, and the "
                .'planner, the reports and the forecast have something to measure your spending against.',
            ctaLabel: "Add income to the {$year} budget",
            ctaUrl: route('budget.index', ['year' => $year]),
            context: ['year' => $year],
        );
    }
}
