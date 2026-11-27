<?php

namespace App\Enums;

use App\Support\CurrentUser;

enum CashFlow: int
{
    case Income = 0;
    case Expense = 1;
    case Transfer = 2;

    /**
     * Both label methods resolve the user's chosen vocabulary rather than taking
     * it as an argument: the wording has to be consistent across every page, and
     * threading a preference through Blade components, CSV services and the
     * grouping closure in <x-category-options> would be an invitation to miss one.
     * CurrentUser answers with the default when there is no user (console, guests).
     */
    public function label(): string
    {
        return CurrentUser::cashFlowTerms()->noun($this);
    }

    /**
     * Which side of the budget is the bad side. Spending more than planned is
     * unfavorable; earning less than planned, or moving less than planned into
     * savings, is unfavorable the other way round. The one definition of
     * "which way is bad", shared by the budget report and the worksheet's
     * variance coloring.
     */
    public function unfavorableWhenOver(): bool
    {
        return $this === self::Expense;
    }

    /**
     * Whether money in this section *leaves* the budget. True for Expense and
     * Transfer alike, which is the one thing they have in common that matters
     * to anything reading a budget for spare income: BudgetRemaining::of()
     * subtracts both.
     *
     * It is what qualifies a category to fund something — a retirement
     * contribution, a debt payment — because a link to an Income category would
     * count the same dollars twice.
     */
    public function leavesBudget(): bool
    {
        return $this !== self::Income;
    }

    public function sectionHeading(): string
    {
        return CurrentUser::cashFlowTerms()->heading($this);
    }

    public function totalLabel(): string
    {
        return CurrentUser::cashFlowTerms()->total($this);
    }
}
