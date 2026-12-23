<?php

namespace App\BudgetPlanning;

use App\Models\Budget;
use App\Models\TrackingEntry;
use App\Services\BudgetFocusService;
use App\Services\BudgetMonthReviewService;
use App\Services\BudgetPlannerReportService;
use App\Services\BudgetSummaryService;
use App\Support\UserClock;
use App\Wizards\WizardSequence;
use Illuminate\Support\Carbon;

/**
 * The budget review walk-through: one tracked month read through three of the
 * budget report's own reports, one per screen — Month in Review, Where to
 * Focus, the Next-Year Planner — then a screen saying what to do about each.
 *
 * It **writes nothing and computes nothing of its own.** Every figure on its
 * screens is what the report it condenses returned, and each screen links to
 * that report in full; the walk-through is an order to read them in, not a
 * fourth report. That is also why it is a GET flow: with nothing to carry but
 * the month, a step is an address, and the browser's own Back works too.
 *
 * Steps are derived (docs/wizard-rules.md): Where to Focus is a stop only when
 * the year has a budget, since without one there is nothing to be over. Only
 * the report on screen is computed; the wrap-up reads each stop's, once.
 */
class BudgetWalkthrough
{
    public readonly WizardSequence $steps;

    /** @var list<int> */
    public readonly array $trackedMonths;

    /** The month under review: the one asked for when it is tracked, else the latest. */
    public readonly ?int $month;

    private Carbon $today;

    public function __construct(
        private BudgetMonthReviewService $months,
        private BudgetFocusService $focus,
        private BudgetPlannerReportService $planner,
        BudgetSummaryService $summary,
        public readonly int $year,
        ?int $month = null,
        ?Carbon $today = null,
    ) {
        $this->today = $today ?? UserClock::today();

        // The month report's own definition of a tracked month: any entry, in
        // a month that has begun.
        $tracked = TrackingEntry::forUser()
            ->where('year', $year)
            ->where('month', '<=', $summary->monthsElapsed($year, $this->today))
            ->distinct()->orderBy('month')->pluck('month')
            ->map(fn ($tracked) => (int) $tracked)->all();
        $this->trackedMonths = $tracked;
        $this->month = $tracked === [] ? null : (in_array($month, $tracked, true) ? $month : end($tracked));

        $budgeted = Budget::forUser()->where('year', $year)->where('amount', '>', 0)->exists();

        $this->steps = WizardSequence::of(array_values(array_map(
            fn (ReviewStop $stop) => ['payload' => $stop, 'label' => $stop->label()],
            array_filter(ReviewStop::cases(), fn (ReviewStop $stop) => $stop !== ReviewStop::Focus || $budgeted),
        )));
    }

    /** Whether there is a tracked month to walk through at all. */
    public function ready(): bool
    {
        return $this->month !== null;
    }

    /** @return array<string, mixed> */
    public function report(ReviewStop $stop): array
    {
        return match ($stop) {
            ReviewStop::Month => $this->months->report($this->year, $this->month, $this->today),
            ReviewStop::Focus => $this->focus->report($this->year, $this->today),
            ReviewStop::Planner => $this->planner->report($this->year, $this->today),
        };
    }

    /**
     * Every stop's report, for the wrap-up, keyed by the stop's value.
     *
     * @return array<string, array<string, mixed>>
     */
    public function reports(): array
    {
        $reports = [];
        foreach ($this->steps->payloads() as $stop) {
            $reports[$stop->value] = $this->report($stop);
        }

        return $reports;
    }

    public function monthName(): string
    {
        return Carbon::create($this->year, $this->month ?? 1, 1)->format('F');
    }
}
