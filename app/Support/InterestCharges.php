<?php

namespace App\Support;

use App\Models\Category;
use App\Models\Transaction;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Interest a lender charged, recognized in the ledger.
 *
 * Until this existed nothing could tell an interest line from any other card
 * outflow (ChargeNotice::interestCaveat() still says so, and is still right
 * about the charge forecast, which does not use this). It is the evidence the
 * debt-unplanned rule rests on: interest posted to an account is proof that a
 * balance was carried, where a balance alone is not, since a card paid in full
 * every month shows one all month too (the honesty test).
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

        $categoryIds = $this->interestCategoryIds();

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

    /** @return list<int> */
    private function interestCategoryIds(): array
    {
        return Category::forUser()->get(['id', 'name'])
            ->filter(fn (Category $category) => self::isInterestCategory($category->name))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }
}
