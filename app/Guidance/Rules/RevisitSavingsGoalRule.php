<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\SavingsGoal;
use App\Models\User;

/**
 * The housekeeping case: an ongoing savings goal — one with no target date —
 * whose target has not been looked at in a year.
 *
 * Ongoing goals are the only ones that need this. A dated goal announces itself
 * when its date arrives; an ongoing one never finishes, so nothing else in the
 * app will ever ask whether $10,000 is still the right emergency fund. The
 * signal is savings_goals.updated_at, which moves when the user edits the goal
 * and does not move when a linked account's balance changes — which is the "has
 * the user revisited this target" question rather than the "has the number
 * moved" one.
 *
 * Two caveats it accepts rather than works around. AccountLinkReleaser and the
 * Account::deleting hook both write current_amount, so releasing a link or
 * deleting a linked account resets the clock; and SavingsGoalController::update
 * touches the row deliberately, so pressing Save with nothing changed counts as
 * a review. A dedicated reviewed-at column would be exact, and is not worth a
 * migration for a nudge.
 *
 * A *fully funded* ongoing goal is nudged too, and is if anything the stronger
 * case: passing a target you set two years ago is the clearest evidence the
 * target is out of date. The copy leads with that when it applies.
 *
 * **A goal whose target the app works out is excluded**, both here and in the
 * dormancy gate. This rule asks "is this number still right?" and can only
 * answer by asking the user to go and look; GoalTargetDriftedRule asks the same
 * question of a derived goal and answers it with an actual figure and a button.
 * Two nudges about one goal, one of them strictly weaker, is the volume problem
 * the volume rule in docs/guidance-framework.md warns about — and unlike most instances of it,
 * this one is a single whereNull away. It reads target_source, the column,
 * which is what that column being a column rather than a JSON key is for.
 */
class RevisitSavingsGoalRule extends GuidanceRule
{
    /** How long an ongoing target may stand before it is worth a second look. */
    private const MONTHS = 12;

    public function key(): string
    {
        return 'revisit-savings-goal';
    }

    public function label(): string
    {
        return 'Revisit an ongoing savings goal';
    }

    public function helpKey(): ?string
    {
        return 'savings-goals';
    }

    public function description(): string
    {
        return 'Savings goals with no deadline whose target has not been looked at in a year.';
    }

    /** Last of the six: housekeeping, not a gap in the plan or a divergence from it. */
    public function priority(): int
    {
        return 60;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    /**
     * Annually resets on 1 January, so a December dismissal would be back three
     * weeks later on the default 30. The question's own window is a year.
     */
    public function snoozeDays(): int
    {
        return 90;
    }

    /**
     * The split that this rule needed most: one query used to answer both "you
     * have no ongoing goals" — much the commonest case, and not something the
     * user has *handled* — and "every ongoing goal was reviewed inside the year",
     * which genuinely is. Only the second is All clear.
     *
     * whereNull is the ongoing test, the same null the model reads isOngoing() off.
     */
    public function dormantReason(User $user): ?string
    {
        return $this->candidates()->doesntExist()
            ? 'once you have a savings goal with no target date'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $stale = $this->candidates()
            ->where('updated_at', '<', now()->subMonths(self::MONTHS))
            ->with('accounts')
            ->ordered()
            ->get();

        if ($stale->isEmpty()) {
            return null;
        }

        $count = $stale->count();

        if ($count > 1) {
            return new Nudge(
                key: $this->key(),
                title: "{$count} ongoing savings goals haven't been checked in a year",
                body: "{$count} of your goals have no target date, and none of their targets has "
                    .'changed in a year. Worth a minute to check the amounts still match what you '
                    .'want set aside.',
                ctaLabel: 'Review your goals',
                ctaUrl: route('savings-goals.index'),
                context: $this->context($stale->pluck('id')->all()),
            );
        }

        $goal = $stale->first();

        return new Nudge(
            key: $this->key(),
            title: "Is your {$goal->name} savings target still right?",
            body: $goal->isFullyFunded()
                ? "You've passed the target you set for {$goal->name}, and it hasn't changed in a "
                    .'year. An ongoing goal has no finish date, so nothing else will ask — is that '
                    .'still the amount you want set aside?'
                : "{$goal->name} has had the same target for a year. An ongoing goal has no finish "
                    .'date, so nothing else will ask whether the number still matches what you are '
                    .'actually saving for.',
            ctaLabel: "Review {$goal->name}",
            ctaUrl: route('savings-goals.index'),
            context: $this->context([$goal->id]),
        );
    }

    /** @param  list<int>  $goalIds */
    private function context(array $goalIds): array
    {
        return ['goal_ids' => $goalIds, 'months' => self::MONTHS];
    }

    /**
     * Ongoing goals the app is not already answering for.
     *
     * whereNull('target_date') is the ongoing test, the same null the model
     * reads isOngoing() off. whereNull('target_source') is the hand-off to
     * GoalTargetDriftedRule — see the docblock. Shared by the gate and the
     * evaluation so the two can never disagree about which goals this rule owns.
     */
    private function candidates()
    {
        return SavingsGoal::forUser()->open()->whereNull('target_date')->whereNull('target_source');
    }
}
