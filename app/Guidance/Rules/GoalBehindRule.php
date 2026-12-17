<?php

namespace App\Guidance\Rules;

use App\Enums\SavingsGoalStatus;
use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Services\StaleFigureReview;
use App\Support\GoalPace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;

/**
 * A dated savings goal that has fallen behind its own trend.
 *
 * Catalog item 5.1. `SavingsGoal::expectedProgress()` exists to answer exactly
 * this and nothing pushed it: the status badge said Behind on the savings page
 * and nowhere else. The nudge quotes the catch-up figure `GoalPace` already
 * works out — what is left, spread over the months to the date — and states it
 * rather than telling the reader to save it. Whether to find the money, move
 * the date or lower the target is theirs to decide; the savings page has all
 * three.
 *
 * ## Disjoint by construction
 *
 * The savings family's fifth, kept apart from the other four the way they are
 * kept apart from each other (the volume rule in docs/guidance-framework.md):
 *
 * - `revisit-savings-goal` and `goal-target-drifted` own *ongoing* goals or
 *   derived targets' recipes; this owns dated goals' pace.
 * - `goal-reached` owns funded goals, and a funded goal is never Behind.
 * - `goal-balance-stale` owns a dated manual goal whose saved-so-far has not
 *   moved in months — and those are **excluded here**, through the very query
 *   that rule asks (`StaleFigureReview::staleGoalCandidates()`). A figure
 *   nobody has touched in half a year makes "behind" untrustworthy anyway, so
 *   the honest question there is the stale one, and one goal never carries
 *   both nudges.
 * - A goal whose date has passed has no `GoalPace` ("save it all this month"
 *   is not a figure anybody can act on); that is catalog 5.2's, unbuilt.
 *
 * A goal started less than a month ago is also left alone: on day one a goal
 * with nothing saved yet is Behind by definition, and saying so is noise.
 *
 * ## The other direction
 *
 * `high-apr-vs-savings` can argue the opposite — pay the card rather than the
 * goal. Neither rule is wrong, and neither is told about the other: this one
 * states a figure and asks nothing of the reader, which is what keeps the two
 * from reading as contradictory instructions.
 */
class GoalBehindRule extends GuidanceRule
{
    public function __construct(private StaleFigureReview $review) {}

    public function key(): string
    {
        return 'goal-behind';
    }

    public function label(): string
    {
        return 'A savings goal is behind its target date';
    }

    public function description(): string
    {
        return 'Goals with a target date whose saved-so-far is short of where the date says it should be.';
    }

    /**
     * Just above `goal-reached`: a goal slipping is more useful to hear about
     * than one finished, but a plan contradiction, a deadline or a stale figure
     * outranks both.
     */
    public function priority(): int
    {
        return 59;
    }

    /** Monthly: the catch-up figure moves every month, and so does the answer. */
    public function cadence(): Cadence
    {
        return Cadence::Monthly;
    }

    public function helpKey(): ?string
    {
        return 'savings-goals';
    }

    public function dormantReason(User $user): ?string
    {
        return $this->candidates()->doesntExist()
            ? 'once you have a savings goal with a target date'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $today = Carbon::today();
        $stale = $this->review
            ->staleGoalCandidates((int) config('finuoso.savings.balance_stale_months'), $today)
            ->pluck('id')
            ->all();

        // status() and GoalPace are both computed off currentAmount(), which a
        // linked goal reads from its accounts — neither can be a where().
        $behind = $this->candidates()
            ->whereNotIn('id', $stale)
            ->where('started_on', '<=', $today->copy()->subMonth())
            ->with('accounts')
            ->get()
            ->filter(fn (SavingsGoal $goal) => $goal->status($today) === SavingsGoalStatus::Behind)
            ->map(fn (SavingsGoal $goal) => ['goal' => $goal, 'pace' => GoalPace::for($goal, $today)])
            ->filter(fn (array $row) => $row['pace'] !== null)
            ->sortByDesc(fn (array $row) => $row['pace']->monthly)
            ->values();

        if ($behind->isEmpty()) {
            return null;
        }

        ['goal' => $goal, 'pace' => $pace] = $behind->first();
        $others = $behind->count() - 1;

        return new Nudge(
            key: $this->key(),
            title: sprintf('Saving for %s now needs about %s a month', $goal->name, Number::currency($pace->monthly, precision: 0)),
            body: sprintf(
                // Named in the body too: the /guidance page shows the rule's
                // label and this body, never the title.
                '%s has %s of %s saved, which is behind where %s says it should be. The %s still to go, '
                .'over the %d %s left, comes to %s a month.%s',
                $goal->name,
                Number::currency($goal->currentAmount()),
                Number::currency((float) $goal->target_amount),
                $goal->target_date->format('F Y'),
                Number::currency($pace->remaining),
                $pace->monthsLeft,
                $pace->monthsLeft === 1 ? 'month' : 'months',
                Number::currency($pace->monthly),
                $others > 0
                    ? sprintf(' %d other %s behind too.', $others, $others === 1 ? 'goal is' : 'goals are')
                    : '',
            ),
            ctaLabel: 'Review your goals',
            ctaUrl: route('savings-goals.index'),
            context: [
                'goal_ids' => $behind->map(fn (array $row) => $row['goal']->id)->all(),
                'monthly' => $pace->monthly,
            ],
        );
    }

    /** Dated, open goals — shared by the gate and the evaluation, GoalReachedRule's arrangement. */
    private function candidates()
    {
        return SavingsGoal::forUser()->open()->whereNotNull('target_date');
    }
}
