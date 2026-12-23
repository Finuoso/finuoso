<?php

namespace App\Guidance\Rules;

use App\Models\DebtAccount;
use App\Models\User;

/** Open debts and no Debt Payoff widget. See WidgetSuggestionRule. */
class SuggestDebtPayoffWidgetRule extends WidgetSuggestionRule
{
    protected function widget(): string
    {
        return 'debt-payoff';
    }

    protected function missingEvidence(User $user): ?string
    {
        return DebtAccount::forUser()->open()->doesntExist() ? 'once you are tracking a debt' : null;
    }

    protected function title(): string
    {
        return 'Keep your debt-free date on your dashboard';
    }

    protected function body(): string
    {
        return 'The Debt Payoff widget shows what you owe, what you pay each month, and when you finish on your current course.';
    }
}
