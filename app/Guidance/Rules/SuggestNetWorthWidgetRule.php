<?php

namespace App\Guidance\Rules;

use App\Models\Account;
use App\Models\Asset;
use App\Models\DebtAccount;
use App\Models\RetirementAccount;
use App\Models\User;

/**
 * Two kinds of thing the Net Worth widget adds up, and no widget. Two, because
 * with one the figure is already on that thing's own page. See
 * WidgetSuggestionRule. A ledger that a retirement account draws its balance from
 * is that account, not a second kind of thing.
 */
class SuggestNetWorthWidgetRule extends WidgetSuggestionRule
{
    protected function widget(): string
    {
        return 'net-worth';
    }

    protected function missingEvidence(User $user): ?string
    {
        $kinds = (int) Account::visible()->whereDoesntHave('retirementAccount')->exists()
            + (int) RetirementAccount::forUser()->exists()
            + (int) Asset::forUser()->exists()
            + (int) DebtAccount::forUser()->open()->exists();

        return $kinds < 2 ? 'once Finuoso knows about both something you own and something else to set it against' : null;
    }

    protected function title(): string
    {
        return 'See your net worth on your dashboard';
    }

    protected function body(): string
    {
        return 'The Net Worth widget adds up what you own and takes away what you owe, from the balances you already keep here.';
    }
}
