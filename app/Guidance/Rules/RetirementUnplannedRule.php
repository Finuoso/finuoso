<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Support\CategoryMatcher;
use App\Support\UserClock;
use Illuminate\Support\Collection;

/**
 * Saving for retirement somewhere the retirement planner cannot see: an
 * adoption rule (docs/guidance-framework.md). Two tiers, strongest first, and
 * only one speaks:
 *
 *  1. **A retirement line in the budget or worksheet** ("401(k)", "IRA",
 *     "Retirement") with money on it this year. That is a contribution by name,
 *     so it is the stronger evidence, and it needs no ledger.
 *  2. **An investment account** in the ledger. It may be a brokerage account
 *     rather than a retirement one, so the copy asks rather than tells, and an
 *     account the reader has said is not for retirement is not asked about.
 *
 * Disjoint from the retirement family by construction: retirement-no-plan is
 * dormant until a retirement account exists, retirement-no-accounts until a
 * plan does, and everything after them needs one or the other. This speaks
 * only while there is neither.
 */
class RetirementUnplannedRule extends GuidanceRule
{
    /** Normalized category names (CategoryMatcher::normalize) that are a retirement contribution. */
    public const RETIREMENT_NAMES = [
        'retirement', 'retirementsavings', 'retirementcontribution', 'retirementcontributions',
        '401k', '401kcontribution', '403b', '457b', 'tsp', 'thriftsavingsplan',
        'ira', 'rothira', 'traditionalira', 'sepira', 'simpleira', 'roth', 'pension',
    ];

    public function key(): string
    {
        return 'retirement-unplanned';
    }

    public function label(): string
    {
        return 'Retirement savings the planner does not know about';
    }

    public function description(): string
    {
        return 'Whether a retirement contribution in your budget, or an investment account, shows saving the retirement planner has not been told about.';
    }

    public function helpKey(): ?string
    {
        return 'retirement';
    }

    public function priority(): int
    {
        return 55;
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
        if (RetirementAccount::forUser()->exists() || RetirementPlan::forUser()->exists()) {
            return null;
        }

        $lines = $this->retirementLines();
        if ($lines->isNotEmpty()) {
            $names = $lines->map(fn (Category $category) => '“'.$category->name.'”')->all();

            return new Nudge(
                key: $this->key(),
                title: count($names) === 1
                    ? "Your budget pays into {$names[0]}, but retirement is not set up"
                    : 'Your budget pays into '.count($names).' retirement lines, but retirement is not set up',
                body: 'Add the account you are paying into, with its balance and what goes in each month, and '
                    .'the retirement planner shows what it grows to and how long it lasts once you stop '
                    .'working.',
                ctaLabel: 'Set up retirement',
                ctaUrl: route('retirement.accounts'),
                context: [
                    'records' => $lines->map(fn (Category $category) => 'category:'.$category->id)->all(),
                ],
            );
        }

        $accounts = Account::visible()->maybeRetirement()->where('active', true)->get();
        if ($accounts->isNotEmpty()) {
            $names = $accounts->pluck('name')->all();

            return new Nudge(
                key: $this->key(),
                title: count($names) === 1
                    ? "Is {$names[0]} for retirement?"
                    : 'Are any of your '.count($names).' investment accounts for retirement?',
                body: 'If you are saving for retirement there, add '
                    .(count($names) === 1 ? 'it' : 'those accounts')
                    .' to the retirement planner with what goes in each month, and it shows what '
                    .'the money grows to and how long it lasts once you stop working.',
                ctaLabel: 'Set up retirement',
                ctaUrl: route('retirement.accounts'),
                context: [
                    'records' => $accounts->map(fn (Account $account) => 'account:'.$account->id)->all(),
                ],
            );
        }

        return null;
    }

    public function rearmsWhen(): ?string
    {
        return 'It comes back sooner if another retirement line or investment account turns up.';
    }

    /** Back for a record the dismissed nudge did not name, debt-unplanned's test. */
    public function rearms(Nudge $nudge, array $answered): bool
    {
        if (! isset($answered['records'])) {
            return false;
        }

        return array_diff($nudge->context['records'], $answered['records']) !== [];
    }

    /**
     * Retirement lines with a budget or a tracked amount this year.
     *
     * @return Collection<int, Category>
     */
    private function retirementLines(): Collection
    {
        $lines = Category::forUser()->ordered()->get()
            ->filter(fn (Category $category) => in_array(
                CategoryMatcher::normalize($category->name), self::RETIREMENT_NAMES, true,
            ));

        if ($lines->isEmpty()) {
            return $lines;
        }

        $year = UserClock::today()->year;
        $ids = $lines->pluck('id');
        $used = Budget::forUser()->where('year', $year)->whereIn('category_id', $ids)
            ->where('amount', '!=', 0)->pluck('category_id')
            ->merge(TrackingEntry::forUser()->where('year', $year)->whereIn('category_id', $ids)
                ->where('amount', '!=', 0)->pluck('category_id'))
            ->unique()->all();

        return $lines->filter(fn (Category $category) => in_array($category->id, $used))->values();
    }
}
