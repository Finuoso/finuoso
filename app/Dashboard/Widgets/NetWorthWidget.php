<?php

namespace App\Dashboard\Widgets;

use App\Dashboard\WidgetType;
use App\Models\Account;
use App\Models\Asset;
use App\Models\DashboardWidget;
use App\Models\DebtAccount;
use App\Models\RetirementAccount;
use App\Support\CurrentUser;
use App\Support\ViewPreference;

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
        return 'Everything you own (accounts, retirement, and assets such as a home) minus everything you owe.';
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

        // A home or a car, counted from its own row rather than from the loan
        // that paid for it, so paying the loan off leaves it here. Null while
        // the reader has chosen to keep property out. See docs/asset-rules.md.
        $hasAssets = Asset::forUser()->exists();
        $includeAssets = ViewPreference::get('dashboard.net_worth_assets');
        $assetTotal = $includeAssets ? Asset::totalForUser() : null;

        $hasData = $accounts->isNotEmpty()
            || $hasAssets
            || RetirementAccount::forUser()->exists()
            || DebtAccount::forUser()->open()->exists();

        return [
            'has_data' => $hasData,
            'has_accounts' => $useAccounts,
            'has_assets' => $hasAssets,
            'account_total' => $accountTotal,
            'retirement_total' => $retirementTotal,
            'asset_total' => $assetTotal,
            'debt_total' => $debtTotal,
            'net_worth' => round($accountTotal + $retirementTotal + ($assetTotal ?? 0) - $debtTotal, 2),
        ];
    }
}
