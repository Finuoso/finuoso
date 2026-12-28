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

        // A card tracked in the ledger that is also a debt is one thing owed,
        // so it counts once, under Debts. Read from the card rather than the
        // debt's stored balance, which is only as fresh as its last save: a
        // payment moves money between two accounts and must not move the total.
        // See the debt account link rule in docs/debt-rules.md.
        $debts = DebtAccount::forUser()->open()->get(['id', 'account_id', 'balance']);
        $owed = $accounts->only($debts->pluck('account_id')->filter()->all())
            ->mapWithKeys(fn (Account $account) => [$account->id => $account->owedBalance()]);

        // The same for a retirement account drawn from a ledger: one holding,
        // counted under Retirement at what the ledger reads now, so moving money
        // into it from checking does not move the total. Whatever the ledger
        // reads below zero stays under Accounts. See the ledger link rule in
        // docs/retirement-rules.md.
        $retirement = RetirementAccount::forUser()->get(['id', 'account_id', 'balance']);
        $held = $accounts->only($retirement->pluck('account_id')->filter()->all())
            ->mapWithKeys(fn (Account $account) => [$account->id => $account->heldBalance()]);

        $accountTotal = round($accounts->sum(fn (Account $account) => $account->currentBalance()) + $owed->sum() - $held->sum(), 2);
        $retirementTotal = round($retirement->sum(fn (RetirementAccount $account) => $held[$account->account_id ?? 0] ?? (float) $account->balance), 2);
        $debtTotal = round($debts->sum(fn (DebtAccount $debt) => $owed[$debt->account_id ?? 0] ?? (float) $debt->balance), 2);

        // A home or a car, counted from its own row rather than from the loan
        // that paid for it, so paying the loan off leaves it here. Null while
        // the reader has chosen to keep property out. See docs/asset-rules.md.
        $hasAssets = Asset::forUser()->exists();
        $includeAssets = ViewPreference::get('dashboard.net_worth_assets');
        $assetTotal = $includeAssets ? Asset::totalForUser() : null;

        $hasData = $accounts->isNotEmpty()
            || $hasAssets
            || $retirement->isNotEmpty()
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
