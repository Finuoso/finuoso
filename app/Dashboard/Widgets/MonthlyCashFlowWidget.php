<?php

namespace App\Dashboard\Widgets;

use App\Dashboard\WidgetType;
use App\Models\Account;
use App\Models\DashboardWidget;
use App\Models\Transaction;
use App\Support\UserClock;

class MonthlyCashFlowWidget extends WidgetType
{
    public function key(): string
    {
        return 'monthly-cash-flow';
    }

    public function label(): string
    {
        return 'Monthly Cash Flow';
    }

    public function description(): string
    {
        return "This month's ledger income vs spending across all accounts (transfers excluded).";
    }

    public function requiresAccounts(): bool
    {
        return true;
    }

    public function data(DashboardWidget $widget): array
    {
        if (! Account::forUser()->exists()) {
            return ['has_accounts' => false];
        }

        // Transfers move money between accounts; counting both legs would
        // inflate income and spending equally.
        // Half-open range [first of month, first of next month): the `date` cast
        // still persists a `00:00:00` time component, so a bare-date upper bound
        // like endOfMonth would string-compare *below* a last-day row and drop it.
        $totals = Transaction::forUser()
            ->whereNull('transfer_id')
            ->where('date', '>=', UserClock::today()->startOfMonth()->toDateString())
            ->where('date', '<', UserClock::today()->startOfMonth()->addMonth()->toDateString())
            ->selectRaw('COALESCE(SUM(CASE WHEN amount > 0 THEN amount ELSE 0 END), 0) as income')
            ->selectRaw('COALESCE(SUM(CASE WHEN amount < 0 THEN -amount ELSE 0 END), 0) as spending')
            ->selectRaw('COUNT(*) as transaction_count')
            ->first();

        $income = round((float) $totals->income, 2);
        $spending = round((float) $totals->spending, 2);

        return [
            'has_accounts' => true,
            'month_label' => UserClock::today()->format('F Y'),
            'income' => $income,
            'spending' => $spending,
            'net' => round($income - $spending, 2),
            'transaction_count' => (int) $totals->transaction_count,
        ];
    }
}
