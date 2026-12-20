<?php

namespace App\Support;

use App\Models\Category;
use App\Models\Transaction;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Interest a lender charged, recognized in the ledger.
 *
 * Two readers. It is the evidence the debt-unplanned rule rests on: interest
 * posted to an account is proof that a balance was carried, where a balance
 * alone is not, since a card paid in full every month shows one all month too
 * (the honesty test). And CardChargeObserver leaves these rows out of a card's
 * charge forecast, because the payoff engine already charges interest from the
 * APR and counting the posted line too would count it twice.
 *
 * Two ways a row reads as interest, either one enough:
 *
 *  - **its payee**, in the words issuers post it under: "INTEREST CHARGE ON
 *    PURCHASES", "PURCHASE INTEREST CHARGE", "INTEREST CHARGE:PURCHASES",
 *    "CASH ADVANCE INTEREST", "FINANCE CHARGE". Matched by LIKE on the
 *    lowercased payee, so it runs the same on SQLite and MySQL;
 *  - **its category**, when the user filed it under one named for interest
 *    ("Interest", "Credit Card Interest", "Finance Charges").
 *
 * **Outflows only.** Money arriving is never interest charged, and the sign is
 * what keeps the lexicon's "interest payment" (interest *earned*, labelled
 * Income) and an issuer's "INTEREST CHARGE REVERSAL" credit from matching. A
 * category named plain "Interest" is common on the income side for the same
 * reason, and the sign settles that too.
 */
class InterestCharges
{
    /** Lowercased fragments an issuer's interest line contains. */
    public const PAYEE_FRAGMENTS = [
        'interest charge',
        'purchase interest',
        'cash advance interest',
        'balance transfer interest',
        'finance charge',
    ];

    /** Category names, normalized by CategoryMatcher::normalize(), that mean interest charged. */
    public const CATEGORY_NAMES = [
        'interest',
        'interestcharges',
        'interestcharged',
        'interestexpense',
        'interestpaid',
        'creditcardinterest',
        'loaninterest',
        'financecharge',
        'financecharges',
        'interestandfinancecharges',
        'interestandfees',
    ];

    /** Whether a payee, as the bank sent it, reads as an interest charge. */
    public static function isInterestPayee(?string $payee): bool
    {
        if ($payee === null) {
            return false;
        }

        $payee = mb_strtolower($payee);

        foreach (self::PAYEE_FRAGMENTS as $fragment) {
            if (str_contains($payee, $fragment)) {
                return true;
            }
        }

        return false;
    }

    /** Whether a category's own name says interest charged. */
    public static function isInterestCategory(string $name): bool
    {
        return in_array(CategoryMatcher::normalize($name), self::CATEGORY_NAMES, true);
    }

    /**
     * Whether one ledger row is an interest charge: an outflow whose payee or
     * category says so. The row-by-row twin of byAccount()'s query, for a caller
     * that already holds the rows.
     *
     * @param  list<int>  $categoryIds  categoryIds(), read once by the caller
     */
    public static function isCharge(Transaction $row, array $categoryIds): bool
    {
        if ((float) $row->amount >= 0) {
            return false;
        }

        return self::isInterestPayee($row->payee)
            || ($row->category_id !== null && in_array((int) $row->category_id, $categoryIds, true));
    }

    /**
     * Interest charged on each of the given accounts since a date, as positive
     * dollars keyed by account id. An account with none is absent, not zero.
     *
     * @param  list<int>  $accountIds
     * @return array<int, float>
     */
    public function byAccount(array $accountIds, CarbonInterface $since): array
    {
        if ($accountIds === []) {
            return [];
        }

        $categoryIds = $this->categoryIds();

        $rows = Transaction::forUser()
            ->whereIn('account_id', $accountIds)
            ->where('date', '>=', $since->toDateString())
            ->where('amount', '<', 0)
            ->where(function (Builder $query) use ($categoryIds) {
                foreach (self::PAYEE_FRAGMENTS as $fragment) {
                    $query->orWhereRaw('LOWER(payee) LIKE ?', ['%'.$fragment.'%']);
                }

                if ($categoryIds !== []) {
                    $query->orWhereIn('category_id', $categoryIds);
                }
            })
            ->groupBy('account_id')
            ->selectRaw('account_id, SUM(amount) AS total')
            ->pluck('total', 'account_id');

        $totals = [];
        foreach ($rows as $accountId => $total) {
            $totals[(int) $accountId] = round(-(float) $total, 2);
        }

        return $totals;
    }

    /**
     * The user's categories named for interest charged.
     *
     * @return list<int>
     */
    public function categoryIds(): array
    {
        return Category::forUser()->get(['id', 'name'])
            ->filter(fn (Category $category) => self::isInterestCategory($category->name))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }
}
