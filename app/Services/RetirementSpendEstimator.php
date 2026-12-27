<?php

namespace App\Services;

use App\Enums\CashFlow;
use App\Enums\SpendingStyle;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\RetirementPlan;
use App\Models\TrackingEntry;
use App\Support\CategoryMatcher;
use App\Support\Data\CategorySynonyms;
use App\Support\RetirementSpendDerivation;
use App\Support\UserClock;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;

/**
 * What retirement is likely to cost, seeded from what this person already
 * spends.
 *
 * The premise the whole retirement page rests on is that a target amount is
 * meaningless without a spend figure to draw against it, and that asking
 * someone to invent that figure from nothing is asking them to guess. They
 * already told the app what they spend — a year of tracked months, or failing
 * that a budget — so the modal opens on their own numbers and asks the only
 * question they can actually answer: *which of these carries on?*
 *
 * **Three sources, tried in order, and the order is the point.** Tracked actuals
 * beat a budget because a budget is an intention and retirement has to be
 * planned against what really happens. The most recent tracked year beats an
 * older one. And no data at all is not a failure state: the modal opens with the
 * groups the user has and zeroes in them, which is still a better start than an
 * empty box, because the *shape* of a life's spending is most of the work.
 *
 * **A partial year is scaled, not summed.** Three months of tracking is a
 * quarter of a year, and reading it as an annual figure would understate the
 * need by a factor of four — the direction of error a retirement plan can least
 * afford. It is scaled by the months that actually carry a figure rather than by
 * the months elapsed, because a category tracked in January and skipped since is
 * a category the user stopped recording, not one that stopped costing.
 *
 * **Every row is one number: what to plan for, in today's dollars.** There is
 * no per-row treatment — inflation is not a per-category decision, it is the
 * single `spend_growth_pct` rate the worksheet grows every row by on its way to
 * the retirement year, so the only thing left for a row to say is its own
 * today's-dollars figure. It opens pre-filled at what the group costs today,
 * and the user edits it directly: type $0 to say a category goes away, type a
 * bigger number to say it grows beyond inflation. Three pre-fills are chosen for
 * the user rather than left at today's figure, and all rest on something
 * already in the database rather than on a guess about how people live:
 *
 * - A category that funds a **debt that will be paid off before the retirement
 *   year** comes out of its group's figure. That is the nicest seam in this build: the
 *   budget-category link on debt_accounts already exists for the debt advisor's
 *   reconciliation card, and it means the app can say "your mortgage is gone by
 *   then" from the user's own figures rather than from an assumption.
 * - **Tax on income** comes out of its group's figure, because the plan already
 *   taxes pre-tax money on the way out. Counting both charged it twice.
 * - A **Discretionary** group keeps its today's figure, but carries a reason —
 *   `categories.show_as` is the user's own classification, and discretionary
 *   spending is precisely the kind that moves at retirement, usually up, on the
 *   things there is finally time for. Naming it is a nudge to reconsider the
 *   number, not a pre-filled change.
 */
class RetirementSpendEstimator
{
    public function __construct(
        private BudgetSummaryService $budgets,
        private RetirementProjector $projector,
        private DebtPayoffCalculator $payoffs,
    ) {}

    /**
     * The rows the guided modal opens on.
     *
     * Reopens an existing derivation rather than rebuilding it, so a user who
     * comes back to revise finds their own answers rather than the seeds they
     * started from. A stored derivation whose rows no longer match the user's
     * groups is *merged* rather than replaced: groups it knows keep their
     * planned figure, groups it does not open on a fresh pre-fill, and groups
     * that have since gone are dropped. Replacing outright would throw away
     * every decision the moment a category was renamed.
     *
     * @return array{
     *   source: string,
     *   source_year: int|null,
     *   rows: list<array{group: string, today: float, planned: float, reason: string|null}>,
     *   total: float,
     *   today_total: float,
     *   other_groups: list<string>,
     *   spend_growth_pct: float,
     *   months_to_retirement: int,
     * }
     */
    public function seed(?RetirementPlan $plan = null, ?Carbon $today = null): array
    {
        $today ??= UserClock::today();

        ['source' => $source, 'year' => $year, 'groups' => $groups] = $this->groupSpend($today);

        $stored = $plan?->spendDerivation() ?? RetirementSpendDerivation::empty();
        $answers = [];

        foreach ($stored->rows as $row) {
            $answers[$row['group']] = $row;
        }

        $suggestions = $this->suggestions($plan, $today, $groups);
        $rows = [];

        foreach ($groups as $group => $monthly) {
            $todayFigure = round($monthly, 2);
            $suggestion = $suggestions[$group] ?? null;
            $answer = $answers[$group] ?? null;

            // The user's own stored answer wins; failing that, a suggested
            // override (a cleared debt's payment left out); failing that,
            // today's own figure. Today's figure always comes from the data,
            // never from the stored blob — the money moved on, and reopening
            // the modal on last year's costs beside this year's decisions is
            // the one way this could quietly go stale without saying so.
            $planned = $answer !== null
                ? (float) $answer['planned']
                : ($suggestion['override'] ?? $todayFigure);

            $rows[] = [
                'group' => $group,
                'today' => $todayFigure,
                'planned' => round($planned, 2),
                'reason' => $suggestion['reason'] ?? null,
            ];
        }

        $shown = array_column($rows, 'group');

        // Groups the user has but which carried nothing in the winning source,
        // and so were dropped by groupSpend() rather than shown at zero (the
        // filter that fix guards against — see groupSpend()'s own comment).
        // Offered back on request rather than by default, the same restraint.
        $otherGroups = Category::forUser()
            ->where('cash_flow', CashFlow::Expense)
            ->distinct()
            ->orderBy('group_name')
            ->pluck('group_name')
            ->reject(fn (string $g) => in_array($g, $shown, true))
            ->values()
            ->all();

        return [
            'source' => $groups === [] ? RetirementSpendDerivation::SOURCE_MANUAL : $source,
            'source_year' => $groups === [] ? null : $year,
            'rows' => $rows,
            'total' => round(array_sum(array_column($rows, 'planned')), 2),
            'today_total' => round(array_sum(array_column($rows, 'today')), 2),
            'other_groups' => $otherGroups,
            // Pre-fills the modal's own inflation box, and lets it preview
            // each row's figure grown to the retirement year exactly as
            // RetirementProjector will — the same rate, read from the same
            // field, so the preview and the eventual projection cannot
            // disagree unless the user changes the box and saves it.
            'spend_growth_pct' => $plan !== null ? (float) $plan->spend_growth_pct : 2.5,
            'months_to_retirement' => $plan !== null ? $this->projector->monthsToRetirement($plan, $today) : 0,
        ];
    }

    /**
     * Today's monthly spend per group, and where the figure came from.
     *
     * **Public because it has a second consumer.** GoalTargetEstimator asks the
     * same question for an emergency-fund goal — how much does this person
     * spend in a month — and there must be exactly one answer to it, or the
     * retirement worksheet and a savings goal will quote different figures for
     * the same user out of the same data. The three-source ladder, the
     * carries-money test and the months-that-carry-a-figure denominator are all
     * things the second caller would otherwise have had to reinvent slightly
     * differently. GoalTargetEstimatorTest pins that the two agree.
     *
     * Per group rather than as one total for the same reason it always was, and
     * it is what lets the goal narrow its basis to the groups a user calls
     * essential without a second query.
     *
     * @return array{source: string, year: int|null, groups: array<string, float>}
     */
    public function groupSpend(Carbon $today): array
    {
        $year = $this->latestTrackedYear();

        if ($year !== null) {
            $groups = $this->trackedByGroup($year);

            // Non-empty is not the test — it has to carry money. A category
            // with a row of zeroes is a group the user has, not a figure to
            // plan against, and BudgetSummaryService in particular answers with
            // every group whether or not it has a budget (its join COALESCEs a
            // missing amount to zero), so an untouched budget year would
            // otherwise be reported as the source of an estimate of nothing.
            if (array_sum($groups) > 0) {
                return [
                    'source' => RetirementSpendDerivation::SOURCE_TRACKED,
                    'year' => $year,
                    'groups' => $groups,
                ];
            }
        }

        $budgeted = $this->budgets->totalsForYear($today->year)['groups'][CashFlow::Expense->value] ?? [];

        if (array_sum($budgeted) > 0) {
            return [
                'source' => RetirementSpendDerivation::SOURCE_BUDGET,
                'year' => $today->year,
                'groups' => array_map(fn (float $annual) => round($annual / 12, 2), $budgeted),
            ];
        }

        // No figures anywhere. The groups still carry the shape of this
        // person's spending, which is most of what the modal is asking about,
        // so they are offered at zero rather than withheld.
        return [
            'source' => RetirementSpendDerivation::SOURCE_MANUAL,
            'year' => null,
            'groups' => Category::forUser()
                ->where('cash_flow', CashFlow::Expense)
                ->distinct()
                ->orderBy('group_name')
                ->pluck('group_name')
                ->mapWithKeys(fn (string $g) => [$g => 0.0])
                ->all(),
        ];
    }

    /**
     * The monthly share of groupSpend() that is one concept's categories —
     * `childcare`, say — read from the same tier, so it can be taken out of
     * that total and land on its own row without the two disagreeing.
     *
     * A category belongs to the concept when its own name or its group's name
     * means it (CategorySynonyms, the HealthTrackedSpendReader rule). Tracked
     * figures are divided by the *group's* distinct months, the denominator
     * trackedByGroup() uses, so the share is exactly the part of that group's
     * rate these categories make up. Zero on the manual tier, where there is
     * no figure to take a share of.
     */
    public function conceptSpend(Carbon $today, string $concept): float
    {
        return round(array_sum(array_column($this->categorySpend(
            $today,
            fn (Category $c) => CategorySynonyms::conceptFor(CategoryMatcher::normalize((string) $c->name)) === $concept
                || CategorySynonyms::conceptFor(CategoryMatcher::normalize((string) $c->group_name)) === $concept,
        ), 'monthly')), 2);
    }

    /**
     * The monthly share of each group in groupSpend() that is tax on income,
     * and the categories it was read from. Two readers leave it out, because
     * neither owes it: an emergency fund covers the months the income stopped,
     * and a retirement projection already takes its own tax off withdrawals.
     * By the category's own name only: a group called Taxes can hold property
     * tax, which both of them do owe.
     *
     * @return array<string, array{monthly: float, names: list<string>}>
     */
    public function incomeTax(Carbon $today): array
    {
        return array_filter(
            $this->categorySpend($today, fn (Category $c) => CategorySynonyms::isIncomeTax(CategoryMatcher::normalize((string) $c->name))),
            fn (array $share) => $share['monthly'] > 0,
        );
    }

    /**
     * What the matching categories cost a month, per group, from the tier
     * groupSpend() answered from and over the same denominators.
     *
     * @param  callable(Category): bool  $matches
     * @return array<string, array{monthly: float, names: list<string>}>
     */
    private function categorySpend(Carbon $today, callable $matches): array
    {
        ['source' => $source, 'year' => $year] = $this->groupSpend($today);

        if ($year === null) {
            return [];
        }

        $categories = Category::forUser()
            ->where('cash_flow', CashFlow::Expense)
            ->ordered()
            ->get(['id', 'name', 'group_name'])
            ->filter($matches);

        if ($categories->isEmpty()) {
            return [];
        }

        $budgeted = $source === RetirementSpendDerivation::SOURCE_BUDGET;

        $totals = ($budgeted ? Budget::forUser() : TrackingEntry::forUser())
            ->where('year', $year)
            ->whereIn('category_id', $categories->pluck('id'))
            ->groupBy('category_id')
            ->selectRaw('category_id, SUM(amount) as total')
            ->pluck('total', 'category_id');

        $months = $budgeted ? collect() : TrackingEntry::forUser()
            ->join('categories', 'categories.id', '=', 'tracking_entries.category_id')
            ->where('categories.cash_flow', CashFlow::Expense)
            ->where('tracking_entries.year', $year)
            ->whereIn('categories.group_name', $categories->pluck('group_name')->unique())
            ->groupBy('categories.group_name')
            ->selectRaw('categories.group_name as group_name, COUNT(DISTINCT tracking_entries.month) as months')
            ->pluck('months', 'group_name');

        return $categories
            ->filter(fn (Category $c) => $totals->has($c->id))
            ->groupBy('group_name')
            ->map(fn ($group, string $name) => [
                'monthly' => round(
                    $group->sum(fn (Category $c) => (float) $totals[$c->id])
                        / ($budgeted ? 12 : max(1, (int) ($months[$name] ?? 1))),
                    2,
                ),
                'names' => $group->pluck('name')->values()->all(),
            ])
            ->all();
    }

    /**
     * The most recent year holding any tracked expense at all.
     */
    private function latestTrackedYear(): ?int
    {
        $year = TrackingEntry::forUser()
            ->join('categories', 'categories.id', '=', 'tracking_entries.category_id')
            ->where('categories.cash_flow', CashFlow::Expense)
            ->max('tracking_entries.year');

        return $year === null ? null : (int) $year;
    }

    /**
     * Tracked expense for one year, per group, as a monthly figure.
     *
     * Scaled by the number of *distinct months that carry a figure* rather than
     * divided by twelve, so a year still in progress reads as a rate rather
     * than as a year that cost a quarter of what it did. Per group, not per
     * year, because a group tracked for three months and one tracked for all
     * twelve are two different rates and averaging them over one denominator
     * would flatten both.
     *
     * @return array<string, float>
     */
    private function trackedByGroup(int $year): array
    {
        return TrackingEntry::forUser()
            ->join('categories', 'categories.id', '=', 'tracking_entries.category_id')
            ->where('categories.cash_flow', CashFlow::Expense)
            ->where('tracking_entries.year', $year)
            ->groupBy('categories.group_name')
            ->selectRaw('categories.group_name as group_name, SUM(tracking_entries.amount) as total, COUNT(DISTINCT tracking_entries.month) as months')
            ->get()
            ->mapWithKeys(fn ($row) => [
                $row->group_name => round((float) $row->total / max(1, (int) $row->months), 2),
            ])
            ->all();
    }

    /**
     * The pre-fill override each group opens on (null means "today's own
     * figure"), and the reason to show beside it.
     *
     * @param  array<string, float>  $groups
     * @return array<string, array{override: float|null, reason: string}>
     */
    private function suggestions(?RetirementPlan $plan, Carbon $today, array $groups): array
    {
        $suggestions = [];

        foreach ($this->discretionaryGroups() as $group => $names) {
            $suggestions[$group] = [
                'override' => null,
                'reason' => $names === null
                    ? 'You marked this discretionary, so it is the kind of spending most likely to change.'
                    : 'You marked '.Arr::join($names, ', ', ' and ').' discretionary, so that part is the kind of '
                        .'spending most likely to change.',
            ];
        }

        // Two parts of a group need no planning for, and only that part comes
        // out: whatever else shares the group carries on. The reasons state the
        // facts and never the pre-fill, since a stored answer outranks it and
        // the reason is shown beside either.
        $out = [];

        // Tax on income is already in the projection, as the rate taken off
        // pre-tax money when it comes out, so a row that kept it would be
        // taxed twice. Only where the plan does take a rate.
        $rate = (float) ($plan?->retirement_tax_rate_pct ?? 0);

        foreach ($rate > 0 ? $this->incomeTax($today) : [] as $group => $tax) {
            $out[$group]['monthly'] = $tax['monthly'];
            $out[$group]['reasons'][] = 'Your plan already takes '.rtrim(rtrim(number_format($rate, 2), '0'), '.')
                .'% tax off pre-tax money as you withdraw it, so '.Arr::join($tax['names'], ', ', ' and ').' ('
                .Number::currency($tax['monthly']).' a month) need not be counted here. If that includes '
                .'property tax, keep that part.';
        }

        foreach ($this->clearedDebtSpend($plan, $today, $rate > 0) as $group => $cleared) {
            $out[$group]['monthly'] = ($out[$group]['monthly'] ?? 0.0) + $cleared['monthly'];
            $whole = round(($groups[$group] ?? 0.0) - $cleared['monthly'], 2) <= 0;
            $out[$group]['reasons'][] = Arr::join($cleared['debts'], ', ', ' and ')
                .(count($cleared['debts']) > 1 ? ' are' : ' is').' scheduled to be paid off before you retire.'
                .($whole || $cleared['monthly'] <= 0 ? '' : ' That is '.Number::currency($cleared['monthly'])
                    .' a month of this group, and the rest carries on.');
        }

        // A fact about a date or a rate beats a classification, so these
        // replace a discretionary group's reason.
        foreach ($out as $group => $part) {
            $suggestions[$group] = [
                'override' => max(0.0, round(($groups[$group] ?? 0.0) - $part['monthly'], 2)),
                'reason' => implode(' ', $part['reasons']),
            ];
        }

        return $suggestions;
    }

    /**
     * Each group with a discretionary category in it: null when every category
     * is one, and otherwise the names that are. A worksheet row is a whole
     * group, so "you marked this" on Food, where only Restaurants was marked,
     * put words in the reader's mouth about Groceries.
     *
     * @return array<string, list<string>|null>
     */
    private function discretionaryGroups(): array
    {
        return Category::forUser()
            ->where('cash_flow', CashFlow::Expense)
            ->ordered()
            ->get(['name', 'group_name', 'show_as'])
            ->groupBy('group_name')
            ->map(fn ($group) => [
                'all' => $group->count(),
                'marked' => $group->where('show_as', SpendingStyle::Discretionary)->pluck('name')->all(),
            ])
            ->filter(fn (array $group) => $group['marked'] !== [])
            ->map(fn (array $group) => count($group['marked']) === $group['all'] ? null : $group['marked'])
            ->all();
    }

    /**
     * What today's spending holds for debts that clear before the retirement
     * year, per group, with the debts that say so.
     *
     * **The linked category's spending, never its whole group.** A mortgage
     * filed under Housing sits beside property tax and repairs, and zeroing the
     * group said those stop with the loan. A category an outliving debt is
     * also paid from stays: some of it is still owed, and nothing says how much.
     *
     * The payoff date comes from DebtPayoffCalculator::yearStartBalances(),
     * which amortizes **one debt on its own minimum payment** and is already
     * what a linked insurance line item reads. That standalone-ness is the
     * whole reason it is the right seam here: running the portfolio simulation
     * instead would tie this suggestion to the debt advisor's current monthly
     * amount, so changing that setting would silently move a retirement
     * suggestion two screens away. On its own minimum a debt clears at its
     * latest plausible date, so a payment dropped here is one the real plan can
     * only beat.
     *
     * @param  bool  $taxOut  income tax has already been taken out, so a tax debt's category is not taken twice
     * @return array<string, array{monthly: float, debts: list<string>}>
     */
    private function clearedDebtSpend(?RetirementPlan $plan, Carbon $today, bool $taxOut): array
    {
        if ($plan === null) {
            return [];
        }

        $retirementYear = $this->projector->retirementYear($plan, $today);

        // Only a real crossing counts, and it has to land on or before the
        // retirement year. Reading a *missing* year as cleared would be the
        // dangerous shortcut: the series stops at the calculator's month cap as
        // well as at a zero balance, so a debt that never pays off would
        // suggest dropping the very spending that outlives the retirement date.
        $cleared = DebtAccount::forUser()->open()
            ->whereNotNull('category_id')
            ->with('category')
            ->get()
            ->filter(fn (DebtAccount $debt) => $debt->category?->cash_flow === CashFlow::Expense)
            ->groupBy('category_id')
            ->filter(fn ($debts) => $debts->every(function (DebtAccount $debt) use ($today, $retirementYear) {
                $year = $this->clearedYear($this->payoffs->yearStartBalances($debt, $today), $today);

                return $year !== null && $year <= $retirementYear;
            }));

        if ($cleared->isEmpty()) {
            return [];
        }

        $spend = $this->categorySpend($today, fn (Category $c) => $cleared->has($c->id)
            && ! ($taxOut && CategorySynonyms::isIncomeTax(CategoryMatcher::normalize((string) $c->name))));

        return $cleared->flatten(1)
            ->groupBy(fn (DebtAccount $debt) => $debt->category->group_name)
            ->map(fn ($debts, string $group) => [
                'monthly' => $spend[$group]['monthly'] ?? 0.0,
                'debts' => $debts->pluck('name')->values()->all(),
            ])
            ->all();
    }

    /**
     * The year a standalone amortization pays the debt off, or null when it
     * never does.
     *
     * Reading this series takes care, because it records a January balance for
     * every year the debt is still alive and then simply *stops*. A payoff
     * therefore shows up two different ways: as a recorded zero when it happens
     * to land in December (the one month whose next January still gets
     * written), and otherwise as the series just ending. Looking only for a
     * zero misses almost every real payoff; treating "no entry for that year"
     * as cleared wrongly clears every debt once the calculator's month cap runs
     * out. So both are handled, and the cap is checked explicitly.
     *
     * @param  array<int, float>  $balances
     */
    private function clearedYear(array $balances, Carbon $today): ?int
    {
        foreach ($balances as $year => $balance) {
            if ($balance <= 0.005) {
                return (int) $year;
            }
        }

        $last = array_key_last($balances);

        // The series ran the whole way and never got there: the debt outlives
        // anything this can say about it.
        return $last === null || $last >= $today->year + intdiv(DebtPayoffCalculator::MAX_MONTHS, 12)
            ? null
            : (int) $last;
    }

    /**
     * Commit a worksheet: the figure, the inflation rate it grows by, and the
     * working that produced it, all together.
     *
     * One write, because they are one fact. A figure stored without its rows
     * cannot be revised or aged, and rows stored without the figure would let
     * the two disagree — which is also why the total is recomputed here from
     * the rows rather than taken from the request. spend_growth_pct is the
     * same plan-level rate RetirementProjector grows this figure by between
     * now and retirement, so saving it here from the worksheet's own inflation
     * box is a second door onto one field, not a second field.
     *
     * @param  list<array{group: string, planned: float}>  $rows
     */
    public function commit(
        RetirementPlan $plan,
        string $source,
        ?int $sourceYear,
        array $rows,
        float $spendGrowthPct,
        ?Carbon $today = null,
    ): void {
        $today ??= UserClock::today();

        $normalized = array_map(fn (array $row) => [
            'group' => (string) $row['group'],
            'planned' => round((float) $row['planned'], 2),
        ], $rows);

        $derivation = RetirementSpendDerivation::make(
            source: $source,
            sourceYear: $sourceYear,
            rows: $normalized,
            builtAt: $today->toDateString(),
        );

        DB::transaction(function () use ($plan, $derivation, $spendGrowthPct) {
            $plan->forceFill([
                'retirement_spend_monthly' => $derivation->total(),
                'spend_derivation' => $derivation->toArray(),
                'spend_growth_pct' => round($spendGrowthPct, 4),
            ])->save();
        });
    }
}
