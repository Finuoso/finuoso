<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Support\CategoryMatcher;
use App\Support\InterestCharges;
use App\Support\UserClock;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * A debt the user is paying for that the debt advisor has never heard of.
 *
 * **The first adoption rule** (docs/guidance-framework.md): every other debt
 * rule is dormant "once you have debts", so a reader paying card interest
 * every month who never opened the advisor got no debt guidance at all. This
 * one reads the evidence a debt leaves elsewhere, in two tiers, strongest
 * first, and speaks for only one of them (the volume rule):
 *
 *  1. **Interest charged** on a ledger account no debt is linked to
 *     (`debt_accounts.account_id`), recognized by App\Support\InterestCharges.
 *     Interest is proof a balance was carried. A balance alone is not, since a
 *     card paid in full shows one all month, which is why ROADMAP's
 *     `debt-not-in-plan` (a card with a balance) was replaced by this.
 *  2. **A loan line in the budget or worksheet** with money on it this year and
 *     no debt linked to it (`debt_accounts.category_id`). Loan names only,
 *     never "Credit Card" or "Credit Card Payment": a pay-in-full reader can
 *     budget a line by either name, so it proves nothing. Card debt rests on
 *     tier 1. This tier needs no ledger, so it serves a worksheet-only reader.
 *
 * Mortgages are left out of both on purpose: many people never want one in a
 * payoff planner, and its interest is posted inside the payment, not as a line.
 *
 * Disjoint from the rest of the family by construction: they all speak about
 * a DebtAccount, and this speaks only where no DebtAccount points at the
 * account or the line. It can sit beside debt-balances-stale when the same card
 * is already modelled but unlinked, and the copy says so ("link it"), since
 * matching a debt to an account by name is the guess this rule exists not to make.
 */
class DebtUnplannedRule extends GuidanceRule
{
    /** Normalized category names (CategoryMatcher::normalize) that are a loan's payment. */
    public const LOAN_NAMES = [
        'loan', 'loans', 'loanpayment', 'loanpayments',
        'studentloan', 'studentloans', 'studentloanpayment', 'studentloanpayments',
        'autoloan', 'autoloans', 'autoloanpayment', 'carloan', 'carloans', 'carloanpayment',
        'carpayment', 'carpayments', 'vehicleloan', 'personalloan', 'personalloans',
    ];

    public function __construct(private InterestCharges $interest) {}

    public function key(): string
    {
        return 'debt-unplanned';
    }

    public function label(): string
    {
        return 'A debt the advisor does not know about';
    }

    public function description(): string
    {
        return 'Whether interest charges or loan payments show up for a debt that is not in the debt advisor.';
    }

    public function helpKey(): ?string
    {
        return 'debt-advisor';
    }

    public function priority(): int
    {
        return 35;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    public function dormantReason(User $user): ?string
    {
        return Account::visible()->doesntExist() && Category::forUser()->doesntExist()
            ? 'once you keep a budget or an account ledger'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $cards = $this->interestByAccount();
        if ($cards->isNotEmpty()) {
            return $this->interestNudge($cards);
        }

        $loans = $this->unlinkedLoanLines();
        if ($loans->isNotEmpty()) {
            return $this->loanNudge($loans);
        }

        return null;
    }

    public function rearmsWhen(): ?string
    {
        return 'It comes back sooner if interest shows up on another account, or another loan appears in your budget.';
    }

    /**
     * Back when something new turns up: an account or a loan line the
     * dismissed nudge did not name. A total that moves is not news, and neither
     * is one of the named records going away.
     */
    public function rearms(Nudge $nudge, array $answered): bool
    {
        if (! isset($answered['records'])) {
            return false;
        }

        return array_diff($nudge->context['records'], $answered['records']) !== [];
    }

    /**
     * Interest charged in the lookback on each visible account no debt links to,
     * at or above the floor, largest first.
     *
     * @return Collection<int, array{account: Account, interest: float}>
     */
    private function interestByAccount(): Collection
    {
        $linked = DebtAccount::forUser()->whereNotNull('account_id')->pluck('account_id');
        $accounts = Account::visible()->whereNotIn('id', $linked)->get()->keyBy('id');

        $months = (int) config('finuoso.guidance.adoption.interest_months', 3);
        $floor = (float) config('finuoso.guidance.adoption.interest_floor', 5);
        $totals = $this->interest->byAccount($accounts->keys()->all(), UserClock::today()->subMonths($months));

        return collect($totals)
            ->filter(fn (float $total) => $total >= $floor)
            ->map(fn (float $total, int $id) => ['account' => $accounts[$id], 'interest' => $total])
            ->sortByDesc('interest')
            ->values();
    }

    /**
     * Loan lines with a budget or a tracked amount this year and no debt linked.
     * Only lines the debt's own picker offers (Category::paysDebt()), or "link it
     * to that line" would be advice nobody could take.
     *
     * @return Collection<int, Category>
     */
    private function unlinkedLoanLines(): Collection
    {
        $linked = DebtAccount::forUser()->whereNotNull('category_id')->pluck('category_id');
        $loans = Category::forUser()->paysDebt()->whereNotIn('id', $linked)->ordered()->get()
            ->filter(fn (Category $category) => in_array(
                CategoryMatcher::normalize($category->name), self::LOAN_NAMES, true,
            ));

        if ($loans->isEmpty()) {
            return $loans;
        }

        $year = UserClock::today()->year;
        $ids = $loans->pluck('id');
        $budgeted = Budget::forUser()->where('year', $year)->whereIn('category_id', $ids)
            ->where('amount', '!=', 0)->pluck('category_id');
        $tracked = TrackingEntry::forUser()->where('year', $year)->whereIn('category_id', $ids)
            ->where('amount', '!=', 0)->pluck('category_id');
        $used = $budgeted->merge($tracked)->unique()->all();

        return $loans->filter(fn (Category $category) => in_array($category->id, $used))->values();
    }

    /** @param  Collection<int, array{account: Account, interest: float}>  $cards */
    private function interestNudge(Collection $cards): Nudge
    {
        $months = (int) config('finuoso.guidance.adoption.interest_months', 3);
        $span = $months === 1 ? 'last month'
            : 'last '.([2 => 'two', 3 => 'three', 4 => 'four', 6 => 'six'][$months] ?? $months).' months';
        $total = Number::currency($cards->sum('interest'));
        $names = $cards->map(fn (array $card) => $card['account']->name)->all();

        $title = count($names) === 1
            ? 'You paid '.$total.' in interest on '.$names[0].' in the '.$span
            : 'You paid '.$total.' in interest across '.count($names).' accounts in the '.$span;

        $body = (count($names) === 1 ? 'Interest means a balance is being carried' : 'Interest on '
            .self::list($names).' means balances are being carried')
            .' from month to month, and the debt advisor does not know about '
            .(count($names) === 1 ? 'it' : 'them').'. Add '.(count($names) === 1 ? 'it' : 'them')
            .' and it will show when '.(count($names) === 1 ? 'it' : 'each').' will be paid off, '
            .'what the interest adds up to, and what paying a little more would save.'
            .$this->linkHint('this account');

        return new Nudge(
            key: $this->key(),
            title: $title,
            body: $body,
            ctaLabel: 'Add to the debt advisor',
            ctaUrl: route('debt-advisor.debts'),
            context: [
                'records' => $cards->map(fn (array $card) => 'account:'.$card['account']->id)->all(),
                'interest' => round($cards->sum('interest'), 2),
            ],
        );
    }

    /** @param  Collection<int, Category>  $loans */
    private function loanNudge(Collection $loans): Nudge
    {
        $names = $loans->map(fn (Category $category) => '“'.$category->name.'”')->all();

        $title = count($names) === 1
            ? 'Your budget pays '.$names[0].', but the debt advisor does not know about the loan'
            : 'Your budget pays '.count($names).' loans the debt advisor does not know about';

        $body = 'Add '.(count($names) === 1 ? 'the loan' : 'the loans behind '.self::list($names))
            .' to the debt advisor to see when '.(count($names) === 1 ? 'it' : 'each').' will be '
            .'paid off and what an extra payment would save. Link '
            .(count($names) === 1 ? 'it to '.$names[0] : 'each to its line')
            .' and the advisor will also read what you budget for it.'
            .$this->linkHint('that line');

        return new Nudge(
            key: $this->key(),
            title: $title,
            body: $body,
            ctaLabel: 'Add to the debt advisor',
            ctaUrl: route('debt-advisor.debts'),
            context: [
                'records' => $loans->map(fn (Category $category) => 'category:'.$category->id)->all(),
            ],
        );
    }

    /**
     * The sentence for a reader who has already modelled this debt but never
     * linked it: the rule cannot tell which unlinked debt it is, so it says so
     * rather than guessing by name.
     */
    private function linkHint(string $what): string
    {
        return DebtAccount::forUser()->open()->exists()
            ? ' If it is already one of your debts there, link it to '.$what.' instead.'
            : '';
    }

    /** @param  list<string>  $names */
    private static function list(array $names): string
    {
        if (count($names) > 3) {
            return implode(', ', array_slice($names, 0, 3)).' and '.(count($names) - 3).' more';
        }

        return count($names) === 1
            ? $names[0]
            : implode(', ', array_slice($names, 0, -1)).' and '.end($names);
    }
}
