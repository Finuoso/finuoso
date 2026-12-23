<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Services\StaleFigureReview;
use App\Support\UserClock;
use Illuminate\Support\Carbon;

/**
 * A dated manual goal whose saved-so-far nobody has touched in months.
 *
 * Catalog 5.8, and the ROADMAP entry the balance review left behind on
 * 2026-09-13: a manual goal's `current_amount` is typed by hand and never moves
 * by itself, so the goal's status, its progress bar and the trend behind them
 * are only as good as the last time somebody opened the form. `/balances` makes
 * the fix one click; this tells somebody to go and make it.
 *
 * **Disjoint from the other savings rules by construction**, which is the bar
 * every rule in this family has had to meet while per-family suppression is
 * unbuilt (catalog §0.1). The query lives in
 * `StaleFigureReview::staleGoalCandidates()` so the page and this rule cannot
 * disagree:
 *
 * - `revisit-savings-goal` owns **ongoing** goals; this requires a target date.
 * - `goal-target-drifted` requires a `target_source`; this requires its absence.
 * - `goal-reached` fires on a **fully funded** dated goal; this skips one.
 * - A **linked** goal is a live sum over its accounts and is never stale, so it
 *   is not a candidate at all.
 *
 * **Deliberately its own rule rather than a clause of `debt-balances-stale`**,
 * whose CTA reaches the same page. That rule is dormant for a reader with no
 * debts, and a reader with nothing but goals is the one most likely to have
 * three stale goals and no other prompt to look at them.
 *
 * The signal is `updated_at`, and the balance review keeps it meaningful: a
 * ticked dated goal is touched even when its figure is unchanged, which is
 * the "I looked and it is still right" answer. Ongoing goals are not touched,
 * for `revisit-savings-goal`'s sake. As with `DebtBalancesStaleRule`, any other
 * edit to the goal also resets the clock, which a dedicated reviewed-at column
 * would avoid and is not worth a migration — hence copy that says *nothing has
 * changed since* rather than *you have not checked since*.
 *
 * Six months rather than the debts' three: a debt's payoff date compounds from
 * its balance, while a goal's figure only feeds its own progress bar.
 */
class GoalBalanceStaleRule extends GuidanceRule
{
    public function __construct(private StaleFigureReview $review) {}

    public function key(): string
    {
        return 'goal-balance-stale';
    }

    public function label(): string
    {
        return 'Savings balances not checked lately';
    }

    public function description(): string
    {
        return 'Goals with a target date, tracked by hand, whose saved-so-far nothing has moved in months.';
    }

    /** Housekeeping, just behind the debt half of the same question. */
    public function priority(): int
    {
        return 69;
    }

    /** Monthly with a 90-day snooze, `DebtBalancesStaleRule`'s reasoning. */
    public function cadence(): Cadence
    {
        return Cadence::Monthly;
    }

    public function snoozeDays(): int
    {
        return 90;
    }

    public function helpKey(): ?string
    {
        return 'savings-goals';
    }

    public function dormantReason(User $user): ?string
    {
        return $this->review->goalCandidates()
            ->whereNotNull('target_date')
            ->whereNull('target_source')
            ->doesntExist()
            ? 'once you have a savings goal with a target date that you track by hand'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $months = (int) config('finuoso.savings.balance_stale_months');

        // Oldest first out of goalCandidates(); funded goals dropped here
        // because isFullyFunded() is cents-exact and cannot be a where().
        $stale = $this->review->staleGoalCandidates($months)->with('accounts')->get()
            ->reject(fn (SavingsGoal $goal) => $goal->isFullyFunded())
            ->values();

        if ($stale->isEmpty()) {
            return null;
        }

        $oldest = Carbon::parse($stale->first()->updated_at);
        $since = UserClock::local($oldest)->format('F Y');
        $count = $stale->count();
        $name = $stale->first()->name;

        return new Nudge(
            key: $this->key(),
            title: $count > 1
                ? "{$count} savings balances have not moved since {$since}"
                : "Is what you have saved towards {$name} still right?",
            body: $count > 1
                ? "Nothing has changed on {$count} of your savings goals since {$since}, and Finuoso "
                    .'cannot see the accounts they are kept in. Whether each one is on track is worked '
                    .'out from those figures.'
                : "Nothing has changed on {$name} since {$since}, and Finuoso cannot see the account "
                    .'it is kept in. Whether it is on track is worked out from that figure.',
            ctaLabel: 'Update your balances',
            ctaUrl: route('balances.index'),
            context: [
                'goal_ids' => $stale->pluck('id')->all(),
                'months' => $months,
                'oldest' => $oldest->toDateString(),
            ],
        );
    }
}
