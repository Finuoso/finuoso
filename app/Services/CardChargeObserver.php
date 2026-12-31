<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Support\ChargeObservation;
use App\Support\DayRange;
use App\Support\InterestCharges;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * How much new spending a linked credit card is actually taking on each month.
 *
 * The debt advisor has always projected payoff dates on the assumption that a
 * card's balance only ever goes down. For a card the user still spends on that
 * is confidently wrong, and wrong by the whole size of the charge: $410/mo of
 * payments against $342/mo of charges is $68/mo of progress, not $410. The
 * ledger already knows the difference, and debt_accounts.account_id already
 * names which account to ask.
 *
 * **This service is the only thing that reads transactions for a debt.**
 * DebtPayoffCalculator stays query-free — it reads a stored monthly_charge
 * column and knows nothing about ledgers — which is what keeps every projection
 * site (all of which clone debts and hand them to the calculator) from
 * acquiring a database dependency. The same reasoning the account-link rule
 * used to keep `balance` a stored column rather than a live read.
 *
 * Three decisions worth not rediscovering:
 *
 * **Complete months only.** The current month is excluded entirely. Three weeks
 * read as a month understates the charge by a quarter, and for a debt tool that
 * is the direction of error that matters — the same partial-period trap
 * RetirementSpendEstimator documents from the other side.
 *
 * **Grouped in PHP, not SQL.** Extracting a month from a date is `strftime` on
 * SQLite and `DATE_FORMAT` on MySQL, and this app runs both (CI's MySQL leg
 * exists to catch exactly that drift). A card carries a couple of hundred rows
 * over six months and `[account_id, date, id]` already indexes them, so
 * fetching and grouping in PHP costs nothing and cannot be dialect-wrong.
 *
 * **Recognized interest is left out.** The engine accrues interest from apr_pct,
 * so an issuer's interest line counted as a charge would be counted twice. A row
 * App\Support\InterestCharges recognizes, by its payee or its category, is
 * dropped from the charges, the gross figure and the category list, and its
 * total is reported as `interestLeftOut` so the modal can say so. The balance
 * readings still count it, because it really is on the balance. An interest
 * line posted under a payee the lexicon does not know is still counted, which
 * is why the category list stays on screen.
 */
class CardChargeObserver
{
    public function __construct(private InterestCharges $interest = new InterestCharges) {}

    /** How many top categories the modal lists as "what is in this number". */
    private const TOP_CATEGORIES = 5;

    /**
     * Read the last N complete months of a card's new charges.
     *
     * Null when the account carries no transactions in the window at all —
     * "we have not seen this card used" is a different statement from "this
     * card is charged $0 a month", and only the second is a forecast. A caller
     * that flattened them would offer a confident zero for a card the app has
     * simply never been shown.
     */
    public function observe(Account $account, ?Carbon $today = null): ?ChargeObservation
    {
        $today ??= UserClock::today();
        $months = (int) config('finuoso.debt.charge_window_months');

        // The window ends at the last day of the *previous* month, so the
        // month in progress never contributes a partial figure.
        $end = $today->copy()->startOfMonth()->subDay()->endOfDay();
        $start = $end->copy()->startOfMonth()->subMonths($months - 1)->startOfDay();

        $rows = Transaction::forUser()
            ->where('account_id', $account->id)
            // A card payment is the inflow leg of a transfer. Excluding
            // transfers is what leaves `charged` describing spending only.
            ->whereNull('transfer_id')
            ->where(DayRange::between('date', $start, $end))
            ->get(['id', 'date', 'amount', 'category_id', 'payee']);

        if ($rows->isEmpty()) {
            return null;
        }

        // After the emptiness check: a card whose only rows are interest has
        // still been seen, and its honest reading is "charged nothing".
        $interestCategories = $this->interest->categoryIds();
        [$interest, $rows] = $rows->partition(fn (Transaction $row) => InterestCharges::isCharge($row, $interestCategories));

        return ChargeObservation::make(
            accountId: $account->id,
            months: $this->monthlyCharges($rows, $start, $months),
            // Gross spending, before refunds are netted off it. Kept alongside
            // the net figure because the two answer different questions and
            // one of them cannot be recovered from the other: the *forecast*
            // wants net (a refund really does reduce what the balance takes
            // on), while "is this card being used or paid down" wants gross.
            //
            // The difference is not academic. A card payment is normally the
            // leg of a transfer and is excluded above — but nothing makes a
            // user record it that way, and a payment entered as a plain inflow
            // is indistinguishable from a refund by sign alone. Net it, and
            // someone who charges $400 and pays $400 every month reads as
            // charging *nothing*, so the app would tell them this card is
            // barely used. Gross sees the $2,400 that actually crossed it.
            grossCharges: $this->grossCharges($rows),
            openingOwed: $this->owedAt($account, $start->copy()->subDay()),
            closingOwed: $this->owedAt($account, $end),
            topCategories: $this->topCategories($rows),
            windowStart: $start->toDateString(),
            windowEnd: $end->toDateString(),
            interestLeftOut: round(-(float) $interest->sum('amount'), 2),
        );
    }

    /**
     * What was paid into a card after one day and through another — the window
     * between two balance readings, for App\Support\DebtProgress.
     *
     * Transfer legs only. A payment entered as a plain inflow cannot be told
     * from a refund by sign (see grossCharges()), so counting inflows would
     * credit a returned purchase as money paid. Null when no payment transfer
     * landed in the window: "the ledger shows none" is not "you paid $0", and
     * the caller falls back to the reading-only sentence rather than printing
     * a confident zero for somebody who records payments some other way.
     */
    public function paymentsBetween(Account $account, Carbon $after, Carbon $through): ?float
    {
        $paid = Transaction::forUser()
            ->where('account_id', $account->id)
            ->whereNotNull('transfer_id')
            ->where('amount', '>', 0)
            // whereDate: the date cast stores a time part on some drivers,
            // and a bare string compare would count the earlier reading's own
            // day, whose payments that reading's balance already reflects.
            ->whereDate('date', '>', $after->toDateString())
            ->whereDate('date', '<=', $through->toDateString())
            ->sum('amount');

        return (float) $paid > 0 ? round((float) $paid, 2) : null;
    }

    /**
     * What was charged to a card after one day and through another — the other
     * half of paymentsBetween(), over the same window, for App\Support\DebtHistory.
     *
     * Gross, for observe()'s reason: a payment entered as a plain inflow cannot
     * be told from a refund, so netting inflows off would let someone who
     * charges $400 and pays $400 read as charging nothing. Null when the card
     * shows no non-transfer activity in the window, never a confident zero.
     */
    public function chargesBetween(Account $account, Carbon $after, Carbon $through): ?float
    {
        $amounts = Transaction::forUser()
            ->where('account_id', $account->id)
            ->whereNull('transfer_id')
            ->whereDate('date', '>', $after->toDateString())
            ->whereDate('date', '<=', $through->toDateString())
            ->pluck('amount');

        if ($amounts->isEmpty()) {
            return null;
        }

        return round((float) -$amounts->filter(fn ($a) => (float) $a < 0)->sum(), 2);
    }

    /**
     * Net new charges per calendar month, every month in the window present
     * even when it saw no activity — a quiet month is a real $0 and dropping it
     * would raise both statistics by shortening the denominator.
     *
     * Signs are already settled by the ledger: inflows positive, outflows
     * negative. So a purchase is negative and a refund is positive, and negating
     * their sum gives net spending with refunds already netted off. A month
     * whose refunds outweigh its purchases is floored at zero rather than
     * carried as a negative charge: it means money came *back*, which the
     * balance already records, and a negative "charge" would read to the engine
     * as an extra payment the user did not make.
     *
     * @param  Collection<int, Transaction>  $rows
     * @return list<array{month: string, label: string, charged: float}>
     */
    private function monthlyCharges(Collection $rows, Carbon $start, int $months): array
    {
        $totals = [];

        foreach ($rows as $row) {
            $key = Carbon::parse($row->date)->format('Y-m');
            $totals[$key] = ($totals[$key] ?? 0.0) + (float) $row->amount;
        }

        $out = [];
        $cursor = $start->copy()->startOfMonth();

        for ($i = 0; $i < $months; $i++) {
            $key = $cursor->format('Y-m');
            $out[] = [
                'month' => $key,
                'label' => $cursor->format('M Y'),
                'charged' => round(max(0.0, -($totals[$key] ?? 0.0)), 2),
            ];
            $cursor->addMonth();
        }

        return $out;
    }

    /**
     * Everything spent on the card across the window, before refunds or
     * mis-recorded payments are netted against it.
     *
     * @param  Collection<int, Transaction>  $rows
     */
    private function grossCharges(Collection $rows): float
    {
        return round($rows->sum(fn (Transaction $row) => min(0.0, (float) $row->amount)) * -1, 2);
    }

    /**
     * What was owed on this card at the end of a given day.
     *
     * Account::owedBalance()'s arithmetic against a date rather than against
     * today — the negated, floored reading a liability needs, matching the
     * figure the account-link rule already writes onto debt_accounts.balance.
     * It counts every transaction, cleared or not, because currentBalance()
     * does; a trend measured on one basis and a balance stored on another would
     * not be comparable.
     */
    private function owedAt(Account $account, Carbon $date): float
    {
        $sum = (float) Transaction::forUser()
            ->where('account_id', $account->id)
            ->where(DayRange::between('date', null, $date))
            ->sum('amount');

        return round(max(0.0, -((float) $account->starting_balance + $sum)), 2);
    }

    /**
     * The largest spending categories in the window, so the modal can show what
     * is actually inside the figure. Read-only: this drives no arithmetic, it
     * exists so a user can *see* an "Annual Fee" line, or an interest line under
     * a name InterestCharges does not know, sitting in the figure.
     *
     * @param  Collection<int, Transaction>  $rows
     * @return list<array{name: string, total: float}>
     */
    private function topCategories(Collection $rows): array
    {
        // A split transaction contributes each split row's own category
        // instead of the transaction's own (stale, source-of-truth-no-more)
        // category_id — same reasoning as TransactionSummaryService.
        $splitsByTransaction = TransactionSplit::query()
            ->whereIn('transaction_id', $rows->pluck('id'))
            ->get(['transaction_id', 'category_id', 'amount'])
            ->groupBy('transaction_id');

        $totals = [];

        foreach ($rows as $row) {
            if ((float) $row->amount >= 0) {
                continue;
            }

            $rowSplits = $splitsByTransaction->get($row->id);
            if ($rowSplits !== null) {
                foreach ($rowSplits as $split) {
                    $key = $split->category_id ?? 0;
                    $totals[$key] = ($totals[$key] ?? 0.0) + (float) $split->amount;
                }

                continue;
            }

            $key = $row->category_id ?? 0;
            $totals[$key] = ($totals[$key] ?? 0.0) - (float) $row->amount;
        }

        if ($totals === []) {
            return [];
        }

        arsort($totals);
        $totals = array_slice($totals, 0, self::TOP_CATEGORIES, true);

        $names = Category::forUser()
            ->whereIn('id', array_filter(array_keys($totals)))
            ->pluck('name', 'id');

        $out = [];
        foreach ($totals as $id => $total) {
            $out[] = [
                'name' => $id === 0 ? 'Uncategorized' : ($names[$id] ?? 'Uncategorized'),
                'total' => round($total, 2),
            ];
        }

        return $out;
    }
}
