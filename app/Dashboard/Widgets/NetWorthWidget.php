<?php

namespace App\Dashboard\Widgets;

use App\Dashboard\WidgetType;
use App\Models\Account;
use App\Models\DashboardWidget;
use App\Models\DebtAccount;
use App\Models\RetirementAccount;
use App\Support\CurrentUser;

class NetWorthWidget extends WidgetType
{
    public function key(): string
    {
        return 'net-worth';
    }

    public function label(): string
    {
        return 'Net Worth';
    }

    public function description(): string
    {
        return 'Everything you own (accounts and retirement) minus everything you owe.';
    }

    public function data(DashboardWidget $widget): array
    {
        // Retirement minus debts is still a net worth worth showing, so this widget
        // stays available when Accounts is off — it just drops the accounts term.
        $useAccounts = CurrentUser::accountsEnabled();

        $accounts = Account::visible()->get();
        $accountTotal = round($accounts->sum(fn (Account $account) => $account->currentBalance()), 2);
        $retirementTotal = round((float) RetirementAccount::forUser()->sum('balance'), 2);
        $debtTotal = round((float) DebtAccount::forUser()->open()->sum('balance'), 2);

        $hasData = $accounts->isNotEmpty()
            || RetirementAccount::forUser()->exists()
            || DebtAccount::forUser()->open()->exists();

        return [
            'has_data' => $hasData,
            'has_accounts' => $useAccounts,
            'account_total' => $accountTotal,
            'retirement_total' => $retirementTotal,
            'debt_total' => $debtTotal,
            'net_worth' => round($accountTotal + $retirementTotal - $debtTotal, 2),
        ];
    }
}
