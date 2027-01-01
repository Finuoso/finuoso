<?php

namespace App\Support;

use App\Enums\AccountType;
use App\Enums\CashFlow;
use App\Models\Account;
use App\Models\SavingsGoal;
use App\Models\TrackingEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;

/**
 * What in this reader's own figures argues for holding a month of expenses,
 * rather than only the starter cushion, while expensive debt is paid down
 * (Level 2 of the emergency-fund ladder).
 *
 * **The choice stays the reader's.** This lists facts beside the checkbox and
 * never ticks it, and never says "you should": a household knows things about
 * its own risk that no table here holds. Each factor is a sentence quoting the
 * reader's own numbers, and each is simply absent when the data to say it is
 * absent: no tracked income, no accounts, no basis. An empty list is "nothing
 * here points either way", not "you are fine".
 *
 * Three, each something the app can actually see:
 *
 * - **Income that dips.** A tracked month of income well below the average is
 *   the household whose next emergency is a short month, and a one-off bill
 *   cushion does not cover a short month.
 * - **A long payoff.** Expensive debt worth several months of these expenses
 *   takes a while to clear, and the cushion has to carry the household through
 *   all of it.
 * - **Little cash outside goals.** Where checking, savings and cash not linked
 *   to any goal hold less than a month, the cushion is the only buffer there is.
 *
 * Deliberately not a score. Three sentences a reader can check are worth more
 * than a number they cannot.
 */
final class EmergencyFundFactors
{
    /** Months of tracked income needed before a dip means anything. */
    private const MIN_INCOME_MONTHS = 4;

    /** How far below the average a month must fall to count as a dip. */
    private const DIP_SHARE = 0.25;

    /** Expensive debt worth at least this many months of expenses is a long payoff. */
    private const LONG_PAYOFF_MONTHS = 3;

    /**
     * @param  float  $monthly  a month of the fund's expenses (the recipe's basis)
     * @return list<string>
     */
    public static function for(float $monthly, ?Carbon $today = null): array
    {
        $today ??= UserClock::today();

        return array_values(array_filter([
            self::incomeDips($today),
            self::longPayoff($monthly),
            self::thinCash($monthly),
        ]));
    }

    private static function incomeDips(Carbon $today): ?string
    {
        // The last twelve whole months, as year*12+month so the window crosses
        // a year boundary in one comparison on both drivers.
        $end = $today->year * 12 + $today->month - 1;
        $start = $end - 11;

        $months = TrackingEntry::forUser()
            ->join('categories', 'categories.id', '=', 'tracking_entries.category_id')
            ->where('categories.cash_flow', CashFlow::Income->value)
            ->whereRaw('(tracking_entries.year * 12 + tracking_entries.month) between ? and ?', [$start, $end])
            ->groupBy('tracking_entries.year', 'tracking_entries.month')
            ->selectRaw('sum(tracking_entries.amount) as total')
            ->pluck('total')
            ->map(fn ($total) => (float) $total)
            ->filter(fn (float $total) => $total > 0);

        if ($months->count() < self::MIN_INCOME_MONTHS) {
            return null;
        }

        $average = $months->avg();
        $lowest = $months->min();

        if ($lowest > $average * (1 - self::DIP_SHARE)) {
            return null;
        }

        return 'Your income has dipped as low as '.Number::currency($lowest).' in a tracked month, against '
            .'an average of '.Number::currency(round($average, 2)).'. A short month is an emergency a '
            .'one-off cushion does not cover.';
    }

    private static function longPayoff(float $monthly): ?string
    {
        if ($monthly <= 0) {
            return null;
        }

        $rate = Rate::plain(EmergencyLadder::highRate());
        $owed = round(EmergencyLadder::read()->expensiveDebts->sum(fn ($debt) => (float) $debt->balance), 2);
        $months = $owed / $monthly;

        if ($months < self::LONG_PAYOFF_MONTHS) {
            return null;
        }

        return 'Your debts at '.$rate.' APR or more total '.Number::currency($owed).', about '.(int) floor($months)
            .' months of these expenses. Paying them off will take a while, and the cushion has to last '
            .'that long.';
    }

    private static function thinCash(float $monthly): ?string
    {
        if ($monthly <= 0 || ! CurrentUser::accountsEnabled()) {
            return null;
        }

        $linked = SavingsGoal::forUser()->open()->with('accounts')->get()
            ->flatMap(fn (SavingsGoal $goal) => $goal->accounts->pluck('id'))
            ->unique();

        $accounts = Account::visible()
            ->where('active', true)
            ->whereIn('type', [AccountType::Checking->value, AccountType::Savings->value, AccountType::Cash->value])
            ->whereNotIn('id', $linked)
            ->get();

        if ($accounts->isEmpty()) {
            return null;
        }

        $cash = round($accounts->sum(fn (Account $account) => $account->currentBalance()), 2);

        if ($cash >= $monthly) {
            return null;
        }

        return 'Outside your goals you hold '.Number::currency(max(0.0, $cash)).' in checking, savings and '
            .'cash, less than a month of these expenses, so the cushion is the only buffer you have.';
    }
}
