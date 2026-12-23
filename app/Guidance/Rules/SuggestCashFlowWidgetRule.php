<?php

namespace App\Guidance\Rules;

use App\Models\Transaction;
use App\Models\User;
use App\Support\UserClock;

/** A ledger in use this month or last, and no Monthly Cash Flow widget. See WidgetSuggestionRule. */
class SuggestCashFlowWidgetRule extends WidgetSuggestionRule
{
    protected function widget(): string
    {
        return 'monthly-cash-flow';
    }

    protected function missingEvidence(User $user): ?string
    {
        // Transfers excluded, as the widget excludes them.
        return Transaction::forUser()->whereNull('transfer_id')
            ->where('date', '>=', UserClock::today()->startOfMonth()->subMonth()->toDateString())
            ->doesntExist() ? 'once an account has recent transactions' : null;
    }

    protected function title(): string
    {
        return "See this month's cash flow on your dashboard";
    }

    protected function body(): string
    {
        return 'The Monthly Cash Flow widget shows what has come in and gone out this month across all your accounts.';
    }
}
