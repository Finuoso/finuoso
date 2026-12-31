<?php

namespace App\BudgetPlanning;

use App\Enums\CashFlow;
use App\Models\Budget;
use App\Models\BudgetItem;
use App\Services\BudgetPlannerReportService;
use App\Support\BudgetRemaining;
use App\Support\NumericInput;
use App\Wizards\WizardSequence;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The next-year budget wizard's content: every line of the year being planned,
 * what each could be set to, and the one write that makes the year.
 *
 * It **reads the Next-Year Planner and never re-derives it**. Each line's
 * suggestion, and the sentence saying which figure the suggestion is, come from
 * BudgetPlannerReportService::report() for the year before — so the wizard and
 * the report can never disagree about what a line's history suggests, and the
 * seed-never-invent rule (docs/help-rules.md) holds by construction: every
 * figure on offer is this user's own budget, their own history with its reason,
 * or one they typed.
 *
 * The steps are the cash-flow sections the user has lines in, in CashFlow
 * order, so a user with no transfer categories is not walked through an empty
 * screen. See the next-year wizard rule in docs/budget-planner-rules.md.
 */
class NextYearPlan
{
    /** The largest annual figure budgets.amount (DECIMAL(12,2)) holds. */
    private const MAX_AMOUNT = 9999999999.99;

    /** @var array<string, mixed> */
    public readonly array $report;

    /**
     * Keyed by category id, in the planner's own order (flow, group, line).
     *
     * @var array<int, array{id: int, name: string, group: string, flow: CashFlow, budget: float, current: ?float, suggested: ?float, reason: string, flags: list<array{key: string, label: string}>, items: int}>
     */
    public readonly array $lines;

    public readonly WizardSequence $steps;

    /**
     * Whether {year} already holds the first-run setup's untouched placeholders,
     * which this plan replaces (the placeholder rule). Each line then starts on
     * its placeholder rather than the basis year's budget, so Next all the way
     * through leaves the year as setup wrote it: a January newcomer's basis year
     * has no budget at all, and starting on it would write $0 everywhere.
     */
    public readonly bool $replacing;

    public function __construct(
        private BudgetPlannerReportService $planner,
        public readonly int $year,
        ?Carbon $today = null,
    ) {
        $this->report = $planner->report($year - 1, $today);
        $this->replacing = Budget::isPlaceholderYear($year);
        $this->lines = $this->linesFrom($this->report);
        $this->steps = WizardSequence::of(array_values(array_map(
            fn (CashFlow $flow) => ['payload' => $flow, 'label' => mb_strtolower($flow->sectionHeading())],
            array_filter(CashFlow::cases(), fn (CashFlow $flow) => $this->linesFor($flow) !== []),
        )));
    }

    public function basisYear(): int
    {
        return $this->year - 1;
    }

    /** What each line's starting figure is called on every screen. */
    public function startingLabel(): string
    {
        return $this->replacing ? 'starting budget' : $this->basisYear().' budget';
    }

    /** @return array<int, array<string, mixed>> */
    public function linesFor(CashFlow $flow): array
    {
        return array_filter($this->lines, fn (array $line) => $line['flow'] === $flow);
    }

    /**
     * The choice a line starts on.
     *
     * Always this year's budget (or its items), even at $0, so a reader who
     * presses Next all the way through has made exactly the copy Manage Budgets
     * would have made, and nothing they did not look at. The wizard's whole worth
     * is putting the suggestion beside each line; taking it is the reader's call,
     * the planner rule's "a guess the reader should make on purpose".
     */
    public function defaultChoice(array $line): PlanChoice
    {
        return $line['items'] > 0 ? PlanChoice::Items : PlanChoice::Budget;
    }

    /**
     * Every line's choice: what was posted where it is valid, the default where
     * not. Tolerant rather than validating, the needs wizard's reasoning — this
     * runs on intermediate screens, and a half-typed figure three steps before
     * Finish is the worst moment to refuse one. An unparseable figure reads as
     * blank, which writes $0, and the review shows it.
     *
     * @return array<int, array{choice: PlanChoice, amount: ?float}>
     */
    public function choices(Request $request): array
    {
        $posted = $request->input('rows', []);
        $posted = is_array($posted) ? $posted : [];
        $choices = [];

        foreach ($this->lines as $id => $line) {
            $row = is_array($posted[$id] ?? null) ? $posted[$id] : [];
            $choice = PlanChoice::tryFrom((string) ($row['choice'] ?? '')) ?? $this->defaultChoice($line);

            // An itemized line is never anything else, and the other two
            // answers need the figure they name to exist.
            $choice = match (true) {
                $line['items'] > 0 => PlanChoice::Items,
                $choice === PlanChoice::Items => $this->defaultChoice($line),
                $choice === PlanChoice::Suggested && $line['suggested'] === null => $this->defaultChoice($line),
                default => $choice,
            };

            $choices[$id] = ['choice' => $choice, 'amount' => $this->number($row['amount'] ?? null)];
        }

        return $choices;
    }

    /** The annual figure a line will be written with. */
    public function amount(array $line, array $choice): float
    {
        return round(match ($choice['choice']) {
            PlanChoice::Budget, PlanChoice::Items => $line['budget'],
            PlanChoice::Suggested => (float) $line['suggested'],
            PlanChoice::Own => $choice['amount'] ?? 0.0,
        }, 2);
    }

    /**
     * What the review shows: each section's total as planned beside this year's
     * budget, Budget Remaining as planned, and every line whose figure moves.
     *
     * @param  array<int, array{choice: PlanChoice, amount: ?float}>  $choices
     * @return array{totals: array<string, array{budget: float, planned: float}>, remaining: array{amount: float, tint: string}, changes: list<array<string, mixed>>, counts: array<string, int>}
     */
    public function summary(array $choices): array
    {
        $totals = [];
        $changes = [];
        $counts = array_fill_keys(array_column(PlanChoice::cases(), 'value'), 0);

        foreach ($this->lines as $id => $line) {
            $planned = $this->amount($line, $choices[$id]);
            $flow = $line['flow']->value;
            $totals[$flow]['budget'] = round(($totals[$flow]['budget'] ?? 0) + $line['budget'], 2);
            $totals[$flow]['planned'] = round(($totals[$flow]['planned'] ?? 0) + $planned, 2);
            $counts[$choices[$id]['choice']->value]++;

            if (abs($planned - $line['budget']) >= 0.005) {
                $changes[] = $line + ['planned' => $planned, 'choice' => $choices[$id]['choice']];
            }
        }

        $planned = array_map(fn (array $total) => $total['planned'], $totals);
        $remaining = BudgetRemaining::of($planned);

        return [
            'totals' => $totals,
            'remaining' => [
                'amount' => $remaining,
                'tint' => BudgetRemaining::tint($remaining, BudgetRemaining::budgeted($planned)),
            ],
            'changes' => $changes,
            'counts' => $counts,
        ];
    }

    /**
     * Write the year, in one transaction: a row for every line, as a blank year
     * makes one (YearNavigationService::createBlankBudget()), each line's note
     * carried as a copy carries it, and an itemized line's items with it.
     *
     * Returns false and writes nothing when the year already has a budget — the
     * Manage Budgets rule's "a year that exists is not created again", checked
     * inside the transaction because a second tab may have made it meanwhile.
     * A year of untouched setup placeholders is replaced, and a note on one wins
     * over the basis year's (the placeholder rule).
     *
     * @param  array<int, array{choice: PlanChoice, amount: ?float}>  $choices
     */
    public function write(array $choices): bool
    {
        return DB::transaction(function () use ($choices) {
            if (! Budget::canBePlanned($this->year)) {
                return false;
            }

            // Placeholders only (checked just above, inside the transaction):
            // the year is written again in full, as if it had no budget. A note
            // leaves a row a placeholder, so any the reader added are kept.
            $notes = Budget::forUser()->where('year', $this->year)->pluck('note', 'category_id');
            Budget::forUser()->where('year', $this->year)->delete();

            $basis = Budget::forUser()->where('year', $this->basisYear())->with('items')->get()->keyBy('category_id');

            foreach ($this->lines as $id => $line) {
                $source = $basis->get($id);
                $budget = Budget::query()->create([
                    'category_id' => $id,
                    'year' => $this->year,
                    'amount' => $this->amount($line, $choices[$id]),
                    'note' => $notes->get($id) ?? $source?->note,
                ]);

                if ($choices[$id]['choice'] === PlanChoice::Items && $source !== null) {
                    foreach ($source->items as $item) {
                        BudgetItem::query()->create([
                            'budget_id' => $budget->id,
                            'bill_id' => $item->bill_id,
                            'name' => $item->name,
                            'amount' => $item->amount,
                            'note' => $item->note,
                            'sort_order' => $item->sort_order,
                        ]);
                    }
                }
            }

            return true;
        });
    }

    /** @return array<int, array<string, mixed>> */
    private function linesFrom(array $report): array
    {
        // get() before pluck(): pluck() replaces the select list, which would
        // drop withCount()'s subquery and read every count as missing.
        $itemCounts = Budget::forUser()->where('year', $this->basisYear())->withCount('items')
            ->get()->pluck('items_count', 'category_id');
        // Replacing setup placeholders: each line starts on its placeholder, and
        // the basis year's items are not carried, since the placeholder is the
        // figure the line would keep.
        $placeholders = $this->replacing
            ? Budget::forUser()->where('year', $this->year)->pluck('amount', 'category_id')
            : collect();
        $lines = [];

        foreach ($report['state'] === 'ready' ? $report['sections'] : [] as $groups) {
            foreach ($groups as $group => $rows) {
                foreach ($rows as $row) {
                    $lines[$row->category_id] = [
                        'id' => $row->category_id,
                        'name' => $row->name,
                        'group' => (string) $group,
                        'flow' => $row->cash_flow,
                        'budget' => (float) ($this->replacing ? ($placeholders[$row->category_id] ?? 0) : $row->annual_budget),
                        'current' => $row->current,
                        'suggested' => $row->suggested === null ? null : (float) $row->suggested,
                        'reason' => (string) $row->reason,
                        'flags' => $row->flags,
                        'items' => $this->replacing ? 0 : (int) ($itemCounts[$row->category_id] ?? 0),
                    ];
                }
            }
        }

        return $lines;
    }

    private function number(mixed $value): ?float
    {
        $value = NumericInput::sanitize(is_scalar($value) ? (string) $value : '');

        if ($value === '' || ! is_numeric($value)) {
            return null;
        }

        return min(max((float) $value, 0.0), self::MAX_AMOUNT);
    }
}
