<?php

namespace App\Guidance\Rules;

use App\Enums\PayrollPart;
use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\Severity;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\BudgetByMonth;
use App\Services\BudgetVarianceService;
use App\Support\UserClock;
use Illuminate\Support\Collection;

/**
 * The threshold-driven case: something tracked this year has run far enough past
 * its budget that the worksheet is already tinting it red.
 *
 * The thresholds are deliberately not restated here. BudgetVarianceService owns
 * what "over" means and what counts as unfavorable — an expense over its share
 * is, an income under its share is — so this rule asks it and looks for cells at
 * its `alert` level. A second copy of that arithmetic would be a second thing to
 * keep in step with config('finuoso.budget_variance'), and the two would disagree
 * the first time either moved.
 *
 * **It says which way each line is off.** The variance judgment counts an
 * income or transfer line coming in *short* as alerting, and that stays: a
 * paycheck $1,700 under plan costs the reader as surely as a grocery overrun.
 * But it is not "over budget", and calling it so sent the reader to Where to
 * Focus, which leaves income out by design and answered "Nothing is over
 * budget", beside a Tracking to Budget widget saying the same. So the lines are
 * split on CashFlow::unfavorableWhenOver(): spending over its share keeps the
 * over-budget nudge, wording and destinations, counted the way Where to Focus
 * and the widget count; income and transfers short get "coming in under
 * budget" and open Category Detail (which reads them as costly when short) or,
 * for several, the worksheet. When both are true the spending leads and the
 * shortfall is one more sentence.
 *
 * requiresAccounts() stays false: this reads tracking entries, which the
 * worksheet writes by hand. It has nothing to do with the ledger, and a user who
 * has turned Accounts off should still hear about it.
 */
class OverBudgetRule extends GuidanceRule
{
    public function __construct(private BudgetVarianceService $variance, private BudgetByMonth $byMonth) {}

    public function key(): string
    {
        return 'over-budget';
    }

    public function label(): string
    {
        return 'Categories running over budget';
    }

    public function helpKey(): ?string
    {
        return 'budget-report';
    }

    public function description(): string
    {
        return 'Tracked months that have run past their share of the budget in the direction that costs you.';
    }

    public function priority(): int
    {
        return 50;
    }

    public function cadence(): Cadence
    {
        return Cadence::Monthly;
    }

    /**
     * Nothing budgeted is nothing to be over — not "you are within budget", which
     * is what the old null claimed. It is also the pre-gate this rule wants on its
     * own merits: three queries and the variance pass all hang off a budget
     * existing, so the exists() is the cheapest possible way to skip them.
     */
    public function dormantReason(User $user): ?string
    {
        $year = (int) UserClock::today()->year;

        return Budget::forUser()->where('year', $year)->doesntExist()
            ? "once {$year} has a budget"
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $year = (int) UserClock::today()->year;

        $budgets = Budget::forUser()->where('year', $year)->pluck('amount', 'category_id');
        // Paycheck tax is left out, as Where to Focus leaves it out: counting it
        // here would open a page that says nothing is over budget.
        $categories = Category::forUser()->get()
            ->reject(fn (Category $category) => $category->payroll_part === PayrollPart::Tax);
        $entries = TrackingEntry::forUser()->where('year', $year)->get()
            ->keyBy(fn (TrackingEntry $entry) => $entry->category_id.'_'.$entry->month);

        $states = $this->variance->cellStates($categories, $entries, $this->byMonth->forYear($year, $budgets));

        // Counted per category rather than per cell: three bad months in one
        // category is one thing to look at, not three, and "3 categories" is what
        // the report the CTA opens will actually show.
        $alertIds = collect($states)
            ->filter(fn (array $state) => $state['level'] === 'alert')
            ->keys()
            ->map(fn (string $cell) => (int) explode('_', $cell)[0])
            ->unique();

        if ($alertIds->isEmpty()) {
            return null;
        }

        // Which way each line is off; see the class docblock.
        [$over, $short] = $categories->whereIn('id', $alertIds)->values()
            ->partition(fn (Category $category) => $category->cash_flow->unfavorableWhenOver());

        return $over->isNotEmpty()
            ? $this->overNudge($year, $over, $short)
            : $this->shortNudge($year, $short);
    }

    /**
     * @param  Collection<int, Category>  $over  spending lines past their share
     * @param  Collection<int, Category>  $short  income and transfer lines short of it
     */
    private function overNudge(int $year, Collection $over, Collection $short): Nudge
    {
        $names = $over->pluck('name');
        $count = $names->count();

        // One line opens that line's own page, month by month. Several open
        // Where to Focus, which ranks them and links each to its own page.
        $ctaUrl = $count === 1
            ? route('reports.budget.category', ['year' => $year, 'category' => $over->first()->id])
            : route('reports.budget.focus', ['year' => $year]);

        return new Nudge(
            key: $this->key(),
            title: $count === 1
                ? "{$names->first()} is running over budget"
                : "{$count} categories are running over budget",
            body: ($count === 1
                ? "At least one month of {$year} came in well past what you budgeted for "
                    ."{$names->first()}. The budget report shows which, and by how much."
                : 'At least one month of '.$year.' came in well past budget for '
                    .$this->list($names).'.')
                // The shortfall is named too, so the one nudge this rule can
                // speak still covers everything the variance judgment flagged.
                .($short->isEmpty() ? '' : ' '.$this->list($short->pluck('name')).' also came in well under budget.'),
            ctaLabel: $count === 1 ? "See {$names->first()} month by month" : 'See where to focus',
            ctaUrl: $ctaUrl,
            severity: Severity::Warning,
            context: [
                'year' => $year,
                'category_ids' => $over->pluck('id')->values()->all(),
                'short_category_ids' => $short->pluck('id')->values()->all(),
            ],
        );
    }

    /**
     * Income or transfers short with no spending over. Not "over budget", and
     * not Where to Focus, which leaves these sections out: one line opens its
     * own Category Detail, several open the year's worksheet.
     *
     * @param  Collection<int, Category>  $short
     */
    private function shortNudge(int $year, Collection $short): Nudge
    {
        $names = $short->pluck('name');
        $count = $names->count();

        return new Nudge(
            key: $this->key(),
            title: $count === 1
                ? "{$names->first()} is coming in under budget"
                : "{$count} categories are coming in under budget",
            body: $count === 1
                ? "At least one month of {$year} came in well under what you budgeted for "
                    ."{$names->first()}. The budget report shows which, and by how much."
                : 'At least one month of '.$year.' came in well under budget for '
                    .$this->list($names).'.',
            ctaLabel: $count === 1 ? "See {$names->first()} month by month" : "Open the {$year} worksheet",
            ctaUrl: $count === 1
                ? route('reports.budget.category', ['year' => $year, 'category' => $short->first()->id])
                : route('tracking.index', ['year' => $year]),
            severity: Severity::Warning,
            context: [
                'year' => $year,
                'category_ids' => [],
                'short_category_ids' => $short->pluck('id')->values()->all(),
            ],
        );
    }

    /** "A", "A and B", "A, B and C", "A, B, C and others". */
    private function list(Collection $names): string
    {
        return $names->take(3)->join(', ', ' and ').($names->count() > 3 ? ' and others' : '');
    }
}
