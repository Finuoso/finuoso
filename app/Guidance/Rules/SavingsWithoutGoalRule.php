<?php

namespace App\Guidance\Rules;

use App\Enums\AccountType;
use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Support\CategoryMatcher;
use App\Support\EmergencyLadder;
use App\Support\UserClock;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * Money being set aside with no goal saying what it is for: an adoption rule
 * for savings goals (docs/guidance-framework.md, the adoption rule). Two tiers,
 * strongest first, and only one speaks:
 *
 *  1. **A savings account** in the ledger holding at least the floor.
 *  2. **A savings line in the budget** ("Savings", "To Savings", "Emergency
 *     Fund") with money on it this year. Needs no ledger, so it serves a
 *     worksheet-only reader.
 *
 * Disjoint from the savings family by construction: every one of those speaks
 * about a goal, and this speaks only while there is no open goal at all. It
 * also steps aside for a reader with a debt at the high rate, where
 * emergency-cushion already says "set up an emergency fund" with better
 * reasons than this rule has.
 */
class SavingsWithoutGoalRule extends GuidanceRule
{
    /** Normalized category names (CategoryMatcher::normalize) that are money set aside. */
    public const SAVINGS_NAMES = [
        'savings', 'saving', 'tosavings', 'savingstransfer', 'transfertosavings', 'savingsdeposit',
        'emergencyfund', 'emergencysavings', 'rainydayfund', 'rainyday',
    ];

    public function key(): string
    {
        return 'savings-without-goal';
    }

    public function label(): string
    {
        return 'Savings with no goal';
    }

    public function description(): string
    {
        return 'Whether money is being set aside, in a savings account or the budget, with no savings goal saying what it is for.';
    }

    public function helpKey(): ?string
    {
        return 'savings-goals';
    }

    public function priority(): int
    {
        return 60;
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
        if (SavingsGoal::forUser()->open()->exists()) {
            return null;
        }

        // emergency-cushion's reader; see the class docblock.
        if (DebtAccount::forUser()->open()->payingDown()->where('apr_pct', '>=', EmergencyLadder::highRate())->exists()) {
            return null;
        }

        $accounts = $this->savingsAccounts();
        if ($accounts->isNotEmpty()) {
            return $this->accountNudge($accounts);
        }

        $lines = $this->savingsLines();
        if ($lines->isNotEmpty()) {
            return $this->lineNudge($lines);
        }

        return null;
    }

    public function rearmsWhen(): ?string
    {
        return 'It comes back sooner if another savings account or savings line turns up.';
    }

    /** Back for a record the dismissed nudge did not name, debt-unplanned's test. */
    public function rearms(Nudge $nudge, array $answered): bool
    {
        if (! isset($answered['records'])) {
            return false;
        }

        return array_diff($nudge->context['records'], $answered['records']) !== [];
    }

    /** @return Collection<int, array{account: Account, balance: float}> */
    private function savingsAccounts(): Collection
    {
        $floor = (float) config('finuoso.guidance.adoption.savings_floor', 500);

        return Account::visible()->where('active', true)->where('type', AccountType::Savings)->get()
            ->map(fn (Account $account) => ['account' => $account, 'balance' => $account->currentBalance()])
            ->filter(fn (array $row) => $row['balance'] >= $floor)
            ->sortByDesc('balance')
            ->values();
    }

    /** @return Collection<int, array{category: Category, amount: float}> */
    private function savingsLines(): Collection
    {
        $lines = Category::forUser()->ordered()->get()
            ->filter(fn (Category $category) => in_array(
                CategoryMatcher::normalize($category->name), self::SAVINGS_NAMES, true,
            ));

        if ($lines->isEmpty()) {
            return collect();
        }

        $budgeted = Budget::forUser()->where('year', UserClock::today()->year)
            ->whereIn('category_id', $lines->pluck('id'))
            ->where('amount', '>', 0)
            ->pluck('amount', 'category_id');

        return $lines->filter(fn (Category $category) => $budgeted->has($category->id))
            ->map(fn (Category $category) => ['category' => $category, 'amount' => (float) $budgeted[$category->id]])
            ->values();
    }

    /** @param  Collection<int, array{account: Account, balance: float}>  $accounts */
    private function accountNudge(Collection $accounts): Nudge
    {
        $total = Number::currency($accounts->sum('balance'), precision: 0);
        $title = $accounts->count() === 1
            ? "You keep {$total} in {$accounts->first()['account']->name} with no savings goal"
            : "You keep {$total} across {$accounts->count()} savings accounts with no savings goal";

        return new Nudge(
            key: $this->key(),
            title: $title,
            body: 'A savings goal says what the money is for, whether that is an emergency fund, a car or '
                .'a trip, and shows how close you are. Link it to the account and it follows the balance '
                .'on its own.',
            ctaLabel: 'Create a savings goal',
            ctaUrl: route('savings-goals.index'),
            context: [
                'records' => $accounts->map(fn (array $row) => 'account:'.$row['account']->id)->all(),
            ],
        );
    }

    /** @param  Collection<int, array{category: Category, amount: float}>  $lines */
    private function lineNudge(Collection $lines): Nudge
    {
        $total = Number::currency($lines->sum('amount'), precision: 0);
        $title = $lines->count() === 1
            ? "Your budget sets aside {$total} in “{$lines->first()['category']->name}” with no savings goal"
            : "Your budget sets aside {$total} for savings with no savings goal";

        return new Nudge(
            key: $this->key(),
            title: $title,
            body: 'A savings goal says what that money is for, whether that is an emergency fund, a car or '
                .'a trip, and shows how close you are. Link it to the budget line and it says when the '
                .'line falls short of what the goal needs.',
            ctaLabel: 'Create a savings goal',
            ctaUrl: route('savings-goals.index'),
            context: [
                'records' => $lines->map(fn (array $row) => 'category:'.$row['category']->id)->all(),
            ],
        );
    }
}
