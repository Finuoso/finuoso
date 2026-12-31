<?php

namespace App\Services;

use App\Enums\CashFlow;
use App\Enums\GoalTargetSource;
use App\Models\Bill;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\InsuranceScenario;
use App\Models\SavingsGoal;
use App\Support\GoalTargetRecommendation;
use App\Support\InsuranceProjectionPools;
use App\Support\RetirementSpendDerivation;
use App\Support\SavingsVersusDebt;
use App\Support\UserClock;
use Illuminate\Support\Carbon;

/**
 * What a savings goal's target amount should be, worked out from the user's own
 * figures.
 *
 * A target amount has always been a number the user invents. For the commonest
 * goals the app already holds what they would be inventing it from — an
 * emergency fund is N months of their own spending, a sinking fund is what they
 * have budgeted for the thing over a year — and this is the sentence that
 * closes that gap, exactly as DebtBudgetReconciler closed it for "extra
 * payment".
 *
 * **The one place a recommendation is computed.** The goal modal, the goal card
 * and GoalTargetDriftedRule all resolve through here, for the reason
 * HighAprVersusSavingsRule's docblock gives about PaymentCapacityService: two
 * surfaces with different ideas of what a goal *should* hold is worse than
 * either of them being imperfect. A rule that nudges about drift and a card that
 * offers the button to fix it must be comparing the same two numbers.
 *
 * **It recommends; it never writes.** Nothing here touches savings_goals —
 * `refresh()` reads a stored recipe and re-runs it, and what the user does with
 * the answer is the controller's business. That is the whole of the
 * recompute-don't-drive decision: target_amount stays a stored, authoritative,
 * NOT NULL figure and every existing reader of it keeps its meaning. See the
 * derived-target rule in docs/savings-goal-rules.md.
 */
class GoalTargetEstimator
{
    /**
     * Below both of these together, a gap between a stored target and what its
     * recipe now says is rounding rather than a decision worth putting in front
     * of anybody.
     *
     * Public, and a pair, for the reason DebtBudgetReconciler::MIN_MEANINGFUL_SURPLUS
     * is public: the card that offers the Update button and
     * GoalTargetDriftedRule that sends the reader to it must use the same test,
     * or a nudge lands on a page with nothing to do. A percentage alone would
     * nag about $40 on a small sinking fund; a dollar floor alone would stay
     * silent on a $600 move in a $60,000 buffer.
     */
    public const MIN_MEANINGFUL_DRIFT = 100.0;

    public const MIN_MEANINGFUL_DRIFT_PCT = 5.0;

    public function __construct(
        private BudgetSummaryService $budgets,
        private RetirementSpendEstimator $spend,
        private InsuranceNeedsProjector $insurance,
    ) {}

    /**
     * Whether a drift reading is worth saying out loud.
     *
     * A bill's price is a figure and not an estimate, so any change to it counts,
     * and so does a new due date.
     *
     * @param  array{was: float, now: float, delta: float, due?: Carbon|null}  $drift
     */
    public static function meaningful(array $drift): bool
    {
        if (array_key_exists('due', $drift)) {
            return $drift['due'] !== null || abs($drift['delta']) >= 1;
        }

        if ($drift['was'] <= 0) {
            return false;
        }

        return abs($drift['delta']) >= self::MIN_MEANINGFUL_DRIFT
            && abs($drift['delta']) / $drift['was'] * 100 >= self::MIN_MEANINGFUL_DRIFT_PCT;
    }

    /**
     * Re-run the recipe a goal already carries. Null when it carries none —
     * a typed target has nothing to recompute, which is not a failure.
     */
    public function refresh(SavingsGoal $goal, ?Carbon $today = null): ?GoalTargetRecommendation
    {
        $source = $goal->target_source;

        // A source whose tool is off reads as a typed target: nothing moves it,
        // nothing nudges about it, and retarget() 404s. Reached only when the
        // operator stops offering the tool, since turning it off yourself
        // releases the recipe first (LifeInsuranceModule::releaseLinks()).
        if ($source === null || ! $source->isAvailable()) {
            return null;
        }

        return $this->recommend($source, $goal->targetDerivation()->params, $today);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function recommend(
        GoalTargetSource $source,
        array $params,
        ?Carbon $today = null,
    ): GoalTargetRecommendation {
        $today ??= UserClock::today();

        return match ($source) {
            GoalTargetSource::MonthsOfExpenses => $this->monthsOfExpenses($params, $today),
            GoalTargetSource::AnnualBudget => $this->annualBudget($params, $today),
            GoalTargetSource::NextBill => $this->nextBill($params, $today),
            GoalTargetSource::DebtBalances => $this->debtBalances($params, $today),
            GoalTargetSource::InsuranceGap => $this->insuranceGap($params, $today),
        };
    }

    /**
     * N months of what this person actually spends.
     *
     * The basis comes from RetirementSpendEstimator::groupSpend(), which is
     * public for this call: it already implements the tracked-actuals → budget →
     * nothing ladder, already scales a part-tracked year by the months that
     * carry a figure rather than by twelve, and already answers per group. A
     * second monthly-expense figure written here would eventually disagree with
     * the retirement worksheet's, out of the same data, for the same user.
     *
     * `groups` narrows the basis to the groups the user calls essential, which
     * is the difference between "six months of my life" and "six months of
     * keeping the lights on". Absent means all of them, the ordinary answer.
     * Unknown group names are simply not found rather than rejected — a group
     * renamed since the goal was saved should degrade to a smaller basis and a
     * drift nudge, not to a 500.
     *
     * @param  array<string, mixed>  $params
     */
    private function monthsOfExpenses(array $params, Carbon $today): GoalTargetRecommendation
    {
        $months = max(1, min(36, (int) ($params['months'] ?? 6)));
        $chosen = is_array($params['groups'] ?? null) ? array_map('strval', $params['groups']) : [];

        $spend = $this->spend->groupSpend($today);
        $groups = $spend['groups'];

        if ($chosen !== []) {
            $groups = array_intersect_key($groups, array_flip($chosen));
        }

        // Tax on income stops when the income does, so a fund for those months
        // need not hold it. The reader's choice, never the app's: a category
        // called Taxes can hold property tax, which carries on.
        $tax = filter_var($params['skip_income_tax'] ?? false, FILTER_VALIDATE_BOOLEAN)
            ? $this->incomeTax($chosen, $today)['monthly']
            : 0.0;

        $basis = round(array_sum($groups) - $tax, 2);

        // Zero is not an answer here, it is the absence of one. groupSpend()
        // reports SOURCE_MANUAL when it found no figures anywhere and returns
        // the user's groups at 0.0, which would otherwise arrive as a
        // confidently recommended $0 emergency fund.
        if ($basis <= 0) {
            return GoalTargetRecommendation::unavailable(
                GoalTargetSource::MonthsOfExpenses,
                $params,
                $tax > 0
                    ? 'There is no spending left to count once income tax is left out.'
                    : ($chosen === []
                    ? 'Track a month or set a budget first — there is no spending here to work from yet.'
                    : 'The groups you picked carry no tracked or budgeted spending yet.'),
            );
        }

        return GoalTargetRecommendation::of(
            source: GoalTargetSource::MonthsOfExpenses,
            // The ladder's two choices ride through untouched: they are not part
            // of the arithmetic, but a recipe re-derived without them (retarget,
            // a save) would silently forget the cushion the user set.
            params: ['months' => $months]
                + ($chosen === [] ? [] : ['groups' => array_values($chosen)])
                + array_intersect_key($params, array_flip(['cushion', 'hold_month', 'skip_income_tax'])),
            amount: $basis * $months,
            basis: $basis,
            basisNoun: ($chosen === []
                ? 'a month of expenses'
                : 'a month across '.$this->list($chosen))
                .($tax > 0 ? ', without income tax' : ''),
            sourceNote: match ($spend['source']) {
                RetirementSpendDerivation::SOURCE_TRACKED => 'averaged over your tracked '.$spend['year'].' months',
                RetirementSpendDerivation::SOURCE_BUDGET => 'from your '.$spend['year'].' budget',
                default => null,
            },
            sourceYear: $spend['year'],
        );
    }

    /**
     * How much of a month's expenses is tax on income, across the groups the
     * fund counts (none named means all), and which categories say so. The
     * modal quotes it beside the choice to leave it out.
     *
     * @param  list<string>  $groups
     * @return array{monthly: float, names: list<string>}
     */
    public function incomeTax(array $groups = [], ?Carbon $today = null): array
    {
        $tax = $this->spend->incomeTax($today ?? UserClock::today());

        if ($groups !== []) {
            $tax = array_intersect_key($tax, array_flip($groups));
        }

        return [
            'monthly' => round(array_sum(array_column($tax, 'monthly')), 2),
            'names' => array_merge(...array_values(array_column($tax, 'names'))),
        ];
    }

    /**
     * A whole year of one budget line — the sinking fund.
     *
     * The target *is* the annual figure rather than a multiple of it, so setting
     * aside a twelfth each month arrives on time. Read from the budget rather
     * than from tracked actuals, which is the opposite choice from the
     * emergency fund and is deliberate: a bill that arrives once a year has no
     * useful monthly average, and the budget is the only place the user has
     * said what they expect it to be.
     *
     * A category is one line; a group is every line under a heading. Both are
     * restricted to money that leaves the budget (Category::moneyOut(), the same
     * filter the debt and retirement funding links use) — an income line has an
     * annual figure too, and saving up a year of your salary is not what this
     * control is for.
     *
     * @param  array<string, mixed>  $params
     */
    private function annualBudget(array $params, Carbon $today): GoalTargetRecommendation
    {
        $categoryId = is_numeric($params['category_id'] ?? null) ? (int) $params['category_id'] : null;
        $groupName = ($params['group_name'] ?? '') !== '' ? (string) $params['group_name'] : null;
        $year = $today->year;

        if ($categoryId === null && $groupName === null) {
            return GoalTargetRecommendation::unavailable(
                GoalTargetSource::AnnualBudget,
                $params,
                'Pick the budget line this goal is saving up for.',
            );
        }

        [$basis, $noun] = $categoryId !== null
            ? $this->categoryBudget($categoryId, $year)
            : $this->groupBudget($groupName, $year);

        if ($noun === null) {
            return GoalTargetRecommendation::unavailable(
                GoalTargetSource::AnnualBudget,
                $params,
                'That budget line is not one of yours any more. Pick another.',
            );
        }

        if ($basis <= 0) {
            return GoalTargetRecommendation::unavailable(
                GoalTargetSource::AnnualBudget,
                $params,
                'Nothing is budgeted for '.$noun.' in '.$year.' yet.',
            );
        }

        return GoalTargetRecommendation::of(
            source: GoalTargetSource::AnnualBudget,
            params: $categoryId !== null ? ['category_id' => $categoryId] : ['group_name' => $groupName],
            amount: $basis,
            basis: $basis,
            basisNoun: 'budgeted for '.$noun,
            sourceNote: 'across '.$year,
            sourceYear: $year,
        );
    }

    /**
     * What a bill's next payment comes to, and when. One paid today answers with
     * the one after it, which is how the goal learns to start over.
     *
     * @param  array<string, mixed>  $params
     */
    private function nextBill(array $params, Carbon $today): GoalTargetRecommendation
    {
        $unavailable = fn (string $reason) => GoalTargetRecommendation::unavailable(GoalTargetSource::NextBill, $params, $reason);

        if (! is_numeric($params['bill_id'] ?? null)) {
            return $unavailable('Pick the bill this goal is saving up for.');
        }

        $bill = Bill::forUser()->outgoing()->with('dates')->find((int) $params['bill_id']);
        if ($bill === null) {
            return $unavailable('That bill is gone. Pick another.');
        }

        $next = $bill->isPaused() ? null : $bill->agenda($today)->next;
        if ($next === null || $next->amount <= 0) {
            return $unavailable($bill->name.' has no payment to come.');
        }

        return GoalTargetRecommendation::of(
            source: GoalTargetSource::NextBill,
            params: ['bill_id' => $bill->id, 'due_on' => $next->on->toDateString()],
            amount: $next->amount,
            basis: $next->amount,
            basisNoun: 'for '.$bill->name,
            sourceNote: 'due '.$next->on->format('M j, Y'),
            sourceYear: $next->on->year,
        );
    }

    /**
     * @return array{0: float, 1: string|null}
     */
    private function categoryBudget(int $categoryId, int $year): array
    {
        $category = Category::forUser()->moneyOut()->find($categoryId);

        if ($category === null) {
            return [0.0, null];
        }

        $amount = Budget::forUser()
            ->where('category_id', $category->id)
            ->where('year', $year)
            ->value('amount');

        return [round((float) $amount, 2), $category->name];
    }

    /**
     * @return array{0: float, 1: string|null}
     */
    private function groupBudget(string $groupName, int $year): array
    {
        $exists = Category::forUser()->moneyOut()->where('group_name', $groupName)->exists();

        if (! $exists) {
            return [0.0, null];
        }

        // A group name is only unique *within* a cash flow, so the two money-out
        // flows are summed rather than one of them picked — the same reason
        // totalsForYear() nests its groups under the cash flow at all.
        $totals = $this->budgets->totalsForYear($year)['groups'];
        $basis = 0.0;

        foreach (CashFlow::cases() as $flow) {
            if ($flow->leavesBudget()) {
                $basis += (float) ($totals[$flow->value][$groupName] ?? 0);
            }
        }

        return [round($basis, 2), $groupName];
    }

    /**
     * What is still owed — the promotional-balance sinking fund.
     *
     * **The one source that carries a verdict on itself.** Saving cash beside a
     * debt loses the spread between what the debt charges and what the cash
     * earns, so for most balances this recipe describes a move the reader should
     * not make — and `HighAprVersusSavingsRule` would go on to tell them so,
     * which is the app arguing with itself. `SavingsVersusDebt` is what settles
     * it: a selection containing anything above the cash rate comes back with
     * the yearly cost of holding it, and a selection wholly on an unexpired
     * promotion comes back with the date the goal has to beat. The figure is
     * produced either way — this states the condition, it does not withhold the
     * answer, which is the advisory footing every notice in this app keeps.
     *
     * Reads `debt_accounts.balance`, the debt advisor's own stored column, never
     * a ledger balance, which is why this source needs no accounts-off gate. An
     * empty `debt_ids` means every debt, the ordinary answer; a list narrows it
     * to the ones the reader means to clear.
     *
     * Ids that no longer name one of the user's debts are simply not matched
     * rather than rejected — a debt cleared and deleted since the goal was saved
     * should shrink the basis and earn a drift nudge, not 500 the page. The same
     * degradation the expense groups take.
     *
     * @param  array<string, mixed>  $params
     */
    private function debtBalances(array $params, Carbon $today): GoalTargetRecommendation
    {
        $ids = is_array($params['debt_ids'] ?? null)
            ? array_values(array_map('intval', $params['debt_ids']))
            : [];

        // Every open debt in one read, split rather than queried twice: the
        // ones outside the selection are what SavingsVersusDebt checks a
        // favorable verdict against.
        [$debts, $others] = DebtAccount::forUser()->open()->orderBy('name')->get()
            ->partition(fn (DebtAccount $debt) => $ids === [] || in_array($debt->id, $ids, true))
            ->map->values();

        $basis = round((float) $debts->sum('balance'), 2);

        if ($basis <= 0) {
            return GoalTargetRecommendation::unavailable(
                GoalTargetSource::DebtBalances,
                $params,
                $debts->isEmpty()
                    ? 'There are no debts here to save against.'
                    : 'Nothing is owed on those debts — there is nothing left to save up for.',
            );
        }

        return GoalTargetRecommendation::of(
            source: GoalTargetSource::DebtBalances,
            params: $ids === [] ? [] : ['debt_ids' => $ids],
            amount: $basis,
            basis: $basis,
            basisNoun: $ids === []
                ? 'owed across all your debts'
                : 'owed on '.$this->list($debts->pluck('name')->all()),
            // Built from the rows already in hand, so the verdict costs no query
            // and cannot be taken of a different set of debts than the figure
            // was. See SavingsVersusDebt for why this source is gated at all.
            caution: SavingsVersusDebt::forDebts($debts, $today, $others),
        );
    }

    /**
     * This year's life-insurance coverage gap — the cover you decline, held.
     *
     * The expensive source: it runs a full needs projection, whose pools are the
     * four queries every insurance page already makes
     * (App\Support\InsuranceProjectionPools, shared so this cannot reach past
     * the accounts-off rule that `Account::visible()` enforces there). It is
     * therefore computed on the savings page and in guidance and nowhere else —
     * never in a dashboard widget.
     *
     * A gap of zero is **unavailable rather than a target of $0**: "your cover
     * is enough" is a real and good answer, and it is not a savings goal.
     *
     * @param  array<string, mixed>  $params
     */
    private function insuranceGap(array $params, Carbon $today): GoalTargetRecommendation
    {
        $scenarioId = is_numeric($params['scenario_id'] ?? null) ? (int) $params['scenario_id'] : null;
        $scenario = $scenarioId === null
            ? null
            : InsuranceScenario::forUser()->find($scenarioId);

        if ($scenario === null) {
            return GoalTargetRecommendation::unavailable(
                GoalTargetSource::InsuranceGap,
                $params,
                'That insurance scenario is not one of yours any more. Pick another.',
            );
        }

        $pools = InsuranceProjectionPools::build();

        $summary = $this->insurance->project(
            $scenario,
            $scenario->lineItems()->with('yearOverrides')->get(),
            $pools['plans'],
            $pools['debts'],
            $pools['retirementAccounts'],
            $pools['accounts'],
            $today,
            $pools['retirementPlan'],
        )['summary'];

        $gap = round((float) $summary['current_gap'], 2);

        if ($gap <= 0) {
            return GoalTargetRecommendation::unavailable(
                GoalTargetSource::InsuranceGap,
                $params,
                $summary['status'] === 'no_items'
                    ? 'This scenario has no needs analysis yet, so there is no shortfall to work from.'
                    : 'This scenario has no coverage shortfall — there is nothing here to self-insure.',
            );
        }

        return GoalTargetRecommendation::of(
            source: GoalTargetSource::InsuranceGap,
            params: ['scenario_id' => $scenario->id],
            amount: $gap,
            basis: $gap,
            basisNoun: 'short of cover on '.$scenario->name,
            sourceNote: 'in '.$summary['current_year'],
            sourceYear: (int) $summary['current_year'],
        );
    }

    /**
     * The stored recipe re-run and compared against what it produced when it was
     * committed — the drift question, asked in one place.
     *
     * The baseline is the **derivation's** own amount rather than the goal's
     * target_amount, so a user who rounded the suggestion is not told their goal
     * has drifted. See GoalTargetDerivation's docblock.
     *
     * @return array{was: float, now: float, delta: float, due?: Carbon|null}|null
     */
    public function drift(SavingsGoal $goal, ?Carbon $today = null): ?array
    {
        return $this->driftFrom($goal, $this->refresh($goal, $today));
    }

    /**
     * The same comparison against a recommendation the caller already has.
     *
     * The savings page wants two readings off one refresh — the drift and the
     * debt source's caution — and running the recipe once per reading would run
     * every recipe twice, including the insurance projection. Splitting the
     * arithmetic out here is what lets it hold the recommendation itself without
     * a second copy of the comparison living in the controller.
     *
     * @return array{was: float, now: float, delta: float, due?: Carbon|null}|null
     */
    public function driftFrom(SavingsGoal $goal, ?GoalTargetRecommendation $fresh): ?array
    {
        $derivation = $goal->targetDerivation();

        if (! $derivation->isDerived() || $fresh === null || ! $fresh->available()) {
            return null;
        }

        $was = $derivation->amount();
        $now = (float) $fresh->amount;

        $drift = ['was' => $was, 'now' => $now, 'delta' => round($now - $was, 2)];
        if ($derivation->source !== GoalTargetSource::NextBill) {
            return $drift;
        }

        $due = $fresh->derivation()->dueOn();

        return $drift + ['due' => $due !== null && $derivation->dueOn()?->isSameDay($due) !== true ? $due : null];
    }

    /**
     * @param  list<string>  $items
     */
    private function list(array $items): string
    {
        if (count($items) === 1) {
            return $items[0];
        }

        $last = array_pop($items);

        return implode(', ', $items).' and '.$last;
    }
}
